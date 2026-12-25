<?php

/**
 * Simple web client
 */
class WebToPay_WebClient {

    const CONNECT_TIMEOUT = 5;

    const KEY_DOWNLOAD_TIMEOUT = 10;

    const GET_CONNECT_TIMEOUT = 30;

    const GET_TIMEOUT = 60;

    const CURL_TIMEOUT = 28;
    const CURL_PEER_VERIFICATION_FAILED = 51;
    const CURL_CA_VERIFICATION_FAILED = 60;
    const CURL_BAD_CA_FILE = 77;

    /**
     * @var string|null
     */
    protected $caFile;

    /**
     * @param string|null $caFile
     */
    public function __construct($caFile = null) {
        $this->caFile = (string) $caFile !== '' ? (string) $caFile : null;
    }

    public function get($uri, array $queryData = array()) {
        if (count($queryData) > 0) {
            $uri .= strpos($uri, '?') === false ? '?' : '&';
            $uri .= http_build_query($queryData, '', '&');
        }
        $url = parse_url($uri);
        $https = strtolower($url['scheme']) === 'https';
        $host = ($https ? 'ssl://' : '') . $url['host'];
        $port = isset($url['port']) ? $url['port'] : ($https ? 443 : 80);
        $deadline = microtime(true) + static::GET_TIMEOUT;
        $fp = $this->withWarnings(function () use ($host, $port, &$errno, &$errstr) {
            return fsockopen($host, $port, $errno, $errstr, min(static::GET_CONNECT_TIMEOUT, static::GET_TIMEOUT));
        }, $warnings);
        if (!$fp) {
            throw new WebToPayException(
                'Cannot connect to ' . $url['host'],
                WebToPayException::E_SERVICE,
                $this->diagnostic(array_merge(array(trim($errno . ' ' . $errstr)), $warnings))
            );
        }

        return $this->parseResponse($this->requestFromStream($fp, $url, $deadline), false);
    }

    /**
     * @param string $uri
     *
     * @return string
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function getKeyMaterial($uri) {
        $url = parse_url($uri);
        if (!is_array($url) || !isset($url['scheme'], $url['host']) || strtolower($url['scheme']) !== 'https') {
            throw new WebToPay_Exception_Configuration('Callback signing keys are fetched only over https');
        }

        if ($this->usesCurl()) {
            return $this->getKeyMaterialWithCurl($uri);
        }

        return $this->downloadKey(function ($deadline) use ($url, $uri) {
            $port = isset($url['port']) ? $url['port'] : 443;
            $fp = $this->connectVerified($url['host'], $port, $deadline);
            return $this->parseKeyMaterialResponse($this->requestFromStream($fp, $url, $deadline, true), $uri);
        });
    }

    private function downloadKey(Closure $download) {
        $deadline = microtime(true) + static::KEY_DOWNLOAD_TIMEOUT;
        try {
            return $download($deadline);
        } catch (WebToPay_WebClient_TransientException $exception) {
            $this->remainingTime($deadline, array($exception->getMessage()));
            return $download($deadline);
        }
    }

    private function withWarnings(Closure $operation, &$warnings) {
        $warnings = array();
        set_error_handler(function ($severity, $message) use (&$warnings) {
            $warnings[] = $message;
            return true;
        }, E_WARNING);
        try {
            $result = $operation();
        } catch (Exception $exception) {
            restore_error_handler();
            throw $exception;
        } catch (Error $error) {
            restore_error_handler();
            throw $error;
        }
        restore_error_handler();
        return $result;
    }

    private function requestFromStream($fp, array $url, $deadline, $keyDownload = false) {
        $path = (isset($url['path']) ? $url['path'] : '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $host = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        $request = "GET " . $path . " HTTP/1.0\r\nHost: " . $host . "\r\nConnection: Close\r\n\r\n";
        try {
            $context = stream_context_get_options($fp);
            $errors = isset($context['webtopay']['caErrors']) ? $context['webtopay']['caErrors'] : array();
            $remaining = (int) ceil($this->remainingTime($deadline, $errors) * 1000000);
            stream_set_timeout($fp, (int) ($remaining / 1000000), $remaining % 1000000);
            $written = $this->withWarnings(function () use ($fp, $request) {
                return fwrite($fp, $request);
            }, $warnings);
            if ($written !== strlen($request)) {
                $errors = array_merge($errors, $warnings);
                if (stream_get_meta_data($fp)['timed_out'] || microtime(true) >= $deadline) {
                    throw $this->timeout($errors);
                }
                $exception = $keyDownload ? 'WebToPay_WebClient_TransientException' : 'WebToPayException';
                throw new $exception('Cannot send HTTP request', WebToPayException::E_SERVICE, $this->diagnostic($errors));
            }
            if (!stream_set_blocking($fp, false)) {
                throw new WebToPayException('Cannot configure HTTP response stream', WebToPayException::E_SERVICE);
            }
            $response = $this->readResponse($fp, $deadline, $errors);
        } catch (Exception $exception) {
            fclose($fp);
            throw $exception;
        } catch (Error $error) {
            fclose($fp);
            throw $error;
        }
        fclose($fp);

        return $response;
    }

    private function readResponse($fp, $deadline, array $errors) {
        $response = '';
        $interruptions = 0;
        $headerEnd = false;
        $length = null;
        while (true) {
            $chunk = @fread($fp, 8192);
            $this->remainingTime($deadline, $errors);
            if ($chunk !== false && $chunk !== '') {
                $interruptions = 0;
                $offset = max(0, strlen($response) - 3);
                $response .= $chunk;
                if ($headerEnd === false) {
                    $headerEnd = strpos($response, "\r\n\r\n", $offset);
                    if ($headerEnd !== false) {
                        $length = $this->contentLength(substr($response, 0, $headerEnd));
                    }
                }
                if ($length !== null && strlen($response) - $headerEnd - 4 >= $length) {
                    return $response;
                }
                continue;
            }
            if (stream_get_meta_data($fp)['eof']) {
                return $response;
            }
            $ready = $this->withWarnings(function () use ($fp, $deadline, $errors) {
                $read = array($fp);
                $write = $except = null;
                $remaining = (int) ceil($this->remainingTime($deadline, $errors) * 1000000);
                return stream_select($read, $write, $except, (int) ($remaining / 1000000), $remaining % 1000000);
            }, $warnings);
            if ($ready === false) {
                if (++$interruptions <= 3 && preg_match('/interrupted system call|\[4\]/i', implode(' ', $warnings))) {
                    continue;
                }
                throw new WebToPayException(
                    'Cannot read HTTP response', WebToPayException::E_SERVICE, $this->diagnostic(array_merge($errors, $warnings))
                );
            }
            if ($ready === 0) {
                $errors[] = 'No HTTP response data before the deadline';
                throw $this->timeout($errors);
            }
        }
    }

    private function diagnostic(array $errors) {
        return new Exception(str_replace(array("\r", "\n"), ' ', implode('; ', array_unique($errors))));
    }

    private function timeout(array $errors) {
        $errors[] = 'HTTP deadline exceeded';
        return new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE, $this->diagnostic($errors));
    }

    private function remainingTime($deadline, array $errors = array()) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw $this->timeout($errors);
        }

        return $remaining;
    }

    /**
     * @param string|false $response
     * @param string $uri
     *
     * @return string
     *
     * @throws WebToPayException
     */
    public function parseKeyMaterialResponse($response, $uri) {
        return $this->parseResponse($response, true);
    }

    private function contentLength($header) {
        return preg_match('/^Content-Length:[ \t]*(\d+)[ \t]*\r?$/im', $header, $length) ? (int) $length[1] : null;
    }

    private function parseResponse($response, $keyDownload) {
        $service = $keyDownload ? ' from the signing key service' : '';
        $parts = explode("\r\n\r\n", (string) $response, 2);
        if (count($parts) !== 2 || !preg_match('#^HTTP/1\.[01] (\d{3})(?:[ \r\n]|$)#', $parts[0], $matches)) {
            if ($keyDownload && $response === '') {
                throw new WebToPay_WebClient_TransientException('Empty HTTP response' . $service, WebToPayException::E_SERVICE);
            }
            throw new WebToPayException('Invalid HTTP response' . $service, WebToPayException::E_SERVICE);
        }
        if ($keyDownload) {
            $this->checkKeyServiceStatus((int) $matches[1]);
        } elseif ((int) $matches[1] !== 200) {
            throw new WebToPayException('Server returned HTTP ' . $matches[1], WebToPayException::E_SERVICE);
        }
        $length = $this->contentLength($parts[0]);
        if ($length !== null && $length !== strlen($parts[1])) {
            if ($keyDownload && $length > strlen($parts[1])) {
                throw new WebToPay_WebClient_TransientException('Incomplete response' . $service, WebToPayException::E_SERVICE);
            }
            throw new WebToPayException('Incomplete response' . $service, WebToPayException::E_SERVICE);
        }

        return trim($parts[1]);
    }

    private function checkKeyServiceStatus($status) {
        if (in_array($status, array(502, 503, 504), true)) {
            throw new WebToPay_WebClient_TransientException('Signing key service returned HTTP ' . $status, WebToPayException::E_SERVICE);
        }
        if ($status !== 200) {
            throw new WebToPayException('Signing key service returned HTTP ' . $status, WebToPayException::E_SERVICE);
        }
    }

    /**
     * @param string $host
     * @param string|null $caFile
     *
     * @return array
     */
    public function getSslOptions($host, $caFile = null) {
        $options = array(
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
        );
        if (PHP_VERSION_ID < 50600) {
            $options['CN_match'] = $host;
            $options['SNI_server_name'] = $host;
        }
        if ($caFile !== null) {
            $options['cafile'] = $caFile;
        }

        return $options;
    }

    /**
     * @param string $uri
     *
     * @return array
     */
    public function getCurlOptions($uri) {
        return array(
            CURLOPT_URL => $uri,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => static::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => static::KEY_DOWNLOAD_TIMEOUT,
        );
    }

    /**
     * @return boolean
     */
    protected function usesCurl() {
        return PHP_VERSION_ID < 50600 && function_exists('curl_init');
    }

    /**
     * @param string $uri
     *
     * @return string
     *
     * @throws WebToPayException
     */
    protected function getKeyMaterialWithCurl($uri) {
        return $this->downloadKey(function ($deadline) use ($uri) {
            return $this->requestKeyWithCurl($uri, $deadline);
        });
    }

    private function requestKeyWithCurl($uri, $deadline) {
        $certificateErrors = array(self::CURL_PEER_VERIFICATION_FAILED, self::CURL_CA_VERIFICATION_FAILED, self::CURL_BAD_CA_FILE);
        $transientErrors = array(CURLE_COULDNT_CONNECT, CURLE_PARTIAL_FILE, CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR);
        $errors = array();
        foreach ($this->getCaFileCandidates(true) as $caFile) {
            $remaining = $this->remainingTime($deadline, $errors);
            $curl = curl_init();
            curl_setopt_array($curl, $this->getCurlOptions($uri));
            if (defined('CURLOPT_TIMEOUT_MS')) {
                curl_setopt($curl, CURLOPT_TIMEOUT_MS, (int) ceil($remaining * 1000));
            } else {
                curl_setopt($curl, CURLOPT_TIMEOUT, (int) ceil($remaining));
            }
            if ($caFile !== null && !@curl_setopt($curl, CURLOPT_CAINFO, $caFile)) {
                $errors[] = $this->describeCaFile($caFile) . ': cannot set CA file';
                curl_close($curl);
                continue;
            }
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            $errorNumber = curl_errno($curl);
            curl_close($curl);
            if ($body === false) {
                $errors[] = $this->describeCaFile($caFile) . ': ' . $error;
            }
            if ($errorNumber === self::CURL_TIMEOUT || microtime(true) >= $deadline) {
                throw $this->timeout($errors);
            }
            if ($body === false) {
                if ($status > 0) {
                    $this->checkKeyServiceStatus((int) $status);
                }
                if (in_array($errorNumber, $transientErrors, true)) {
                    throw $this->connectionFailure($errors, true);
                }
                if (!in_array($errorNumber, $certificateErrors, true)) {
                    break;
                }
                continue;
            }
            $this->checkKeyServiceStatus($status);

            return trim($body);
        }

        throw $this->connectionFailure($errors);
    }

    /**
     * @param string $host
     * @param integer $port
     * @param float $deadline
     *
     * @return resource
     *
     * @throws WebToPayException
     */
    protected function connectVerified($host, $port, $deadline) {
        $errors = array();
        foreach ($this->getCaFileCandidates(PHP_VERSION_ID >= 50600) as $caFile) {
            $timeout = min(static::CONNECT_TIMEOUT, $this->remainingTime($deadline, $errors));
            $start = microtime(true);
            $fp = $this->withWarnings(function () use ($host, $port, $timeout, $caFile, &$errno, &$errstr) {
                return stream_socket_client(
                    'ssl://' . $host . ':' . $port,
                    $errno,
                    $errstr,
                    $timeout,
                    STREAM_CLIENT_CONNECT,
                    stream_context_create(array('ssl' => $this->getSslOptions($host, $caFile)))
                );
            }, $warnings);
            if ($fp) {
                if ($errors) {
                    stream_context_set_option($fp, 'webtopay', 'caErrors', $errors);
                }
                return $fp;
            }
            $error = trim(implode(' ', $warnings) . ' ' . $errstr);
            $errors[] = $this->describeCaFile($caFile) . ': ' . $error;
            if (stripos($error, 'timed out') !== false || microtime(true) - $start >= $timeout) {
                throw $this->timeout($errors);
            }
            if (!preg_match('/open_basedir|certificate|cafile|CA file|verify locations|verify failed|peer CN/i', $error)) {
                $transient = $errno !== 0 || preg_match('/connection reset|broken pipe|unexpected eof/i', $error);
                throw $this->connectionFailure($errors, $transient);
            }
        }

        throw $this->connectionFailure($errors);
    }

    private function connectionFailure(array $errors, $transient = false) {
        if ($errors === array()) {
            $errors[] = 'no CA bundle is configured or readable; set the caFile option';
        }

        $message = 'Cannot establish a verified connection to the signing key service';
        if ($transient) {
            return new WebToPay_WebClient_TransientException($message, WebToPayException::E_SERVICE, $this->diagnostic($errors));
        }
        return new WebToPayException($message, WebToPayException::E_SERVICE, $this->diagnostic($errors));
    }

    /**
     * @param string|null $caFile
     *
     * @return string
     */
    protected function describeCaFile($caFile) {
        return $caFile === null ? 'default store' : $caFile;
    }

    /**
     * @param boolean $withDefaultStore
     *
     * @return array
     */
    public function getCaFileCandidates($withDefaultStore) {
        $candidates = array();
        if ($this->caFile !== null) {
            $candidates[] = $this->caFile;
        }
        if ($withDefaultStore) {
            $candidates[] = null;
        }
        foreach ($this->getCaBundles() as $bundle) {
            if (!in_array($bundle, $candidates, true)) {
                $candidates[] = $bundle;
            }
        }

        return $candidates;
    }

    /**
     * @return array
     */
    protected function getCaBundles() {
        $bundles = array_filter(array(
            (string) ini_get('openssl.cafile'),
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ), 'strlen');
        if ((string) ini_get('open_basedir') === '') {
            $bundles = array_filter($bundles, 'is_readable');
        }

        return array_values($bundles);
    }
}

class WebToPay_WebClient_TransientException extends WebToPayException {
}
