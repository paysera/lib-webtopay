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
        $https = $url['scheme'] === 'https';
        $host = ($https ? 'ssl://' : '') . $url['host'];
        $port = isset($url['port']) ? $url['port'] : ($https ? 443 : 80);
        $deadline = microtime(true) + static::GET_TIMEOUT;
        $fp = @fsockopen($host, $port, $errno, $errstr, self::GET_CONNECT_TIMEOUT);
        if (!$fp) {
            $message = stripos($errstr, 'timed out') !== false ? 'HTTP request timed out' : 'Cannot connect to ' . $url['host'];
            throw new WebToPayException($message, WebToPayException::E_SERVICE, new Exception($errno . ' ' . $errstr));
        }

        $parts = explode("\r\n\r\n", $this->requestFromStream($fp, $url, $deadline), 2);
        if (count($parts) !== 2) {
            throw new WebToPayException('Invalid HTTP response', WebToPayException::E_SERVICE);
        }

        return trim($parts[1]);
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

        $port = isset($url['port']) ? $url['port'] : 443;
        $deadline = microtime(true) + static::KEY_DOWNLOAD_TIMEOUT;
        $fp = $this->connectVerified($url['host'], $port, $deadline);

        return $this->parseKeyMaterialResponse($this->requestFromStream($fp, $url, $deadline), $uri);
    }

    private function requestFromStream($fp, array $url, $deadline) {
        $path = (isset($url['path']) ? $url['path'] : '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $host = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        $request = "GET " . $path . " HTTP/1.0\r\nHost: " . $host . "\r\nConnection: Close\r\n\r\n";
        $response = '';
        try {
            $this->setRemainingStreamTimeout($fp, $deadline);
            if (@fwrite($fp, $request) !== strlen($request)) {
                $this->checkStreamDeadline($fp, $deadline);
                throw new WebToPayException('Cannot send HTTP request', WebToPayException::E_SERVICE);
            }
            if (!stream_set_blocking($fp, false)) {
                throw new WebToPayException('Cannot configure HTTP response stream', WebToPayException::E_SERVICE);
            }
            while (!feof($fp)) {
                $chunk = @fread($fp, 8192);
                $remaining = (int) ceil($this->remainingTime($deadline) * 1000000);
                if ($chunk !== false && $chunk !== '') {
                    $response .= $chunk;
                    continue;
                }
                if (feof($fp)) {
                    break;
                }
                $read = array($fp);
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, (int) ($remaining / 1000000), $remaining % 1000000);
                if ($ready === false) {
                    throw new WebToPayException('Cannot read HTTP response', WebToPayException::E_SERVICE);
                }
                if ($ready === 0) {
                    throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
                }
            }
        } catch (Exception $exception) {
            fclose($fp);
            throw $exception;
        }
        fclose($fp);

        return $response;
    }

    private function setRemainingStreamTimeout($fp, $deadline) {
        $remaining = (int) ceil($this->remainingTime($deadline) * 1000000);
        stream_set_timeout($fp, (int) ($remaining / 1000000), $remaining % 1000000);
    }

    private function checkStreamDeadline($fp, $deadline) {
        $metadata = stream_get_meta_data($fp);
        if ($metadata['timed_out'] || microtime(true) >= $deadline) {
            throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
        }
    }

    private function remainingTime($deadline) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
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
        $parts = explode("\r\n\r\n", (string) $response, 2);
        if (count($parts) !== 2 || !preg_match('#^HTTP/1\.[01] (\d{3})(?:[ \r\n]|$)#', $parts[0], $matches)) {
            throw new WebToPayException('Invalid HTTP response from the signing key service', WebToPayException::E_SERVICE);
        }
        $this->checkKeyServiceStatus((int) $matches[1]);
        if (preg_match('/^Content-Length:\s*(\d+)\s*$/im', $parts[0], $length)
            && (int) $length[1] !== strlen($parts[1])
        ) {
            throw new WebToPayException('Incomplete response from the signing key service', WebToPayException::E_SERVICE);
        }

        return trim($parts[1]);
    }

    private function checkKeyServiceStatus($status) {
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
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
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
        $deadline = microtime(true) + static::KEY_DOWNLOAD_TIMEOUT;
        $certificateErrors = array(self::CURL_PEER_VERIFICATION_FAILED, self::CURL_CA_VERIFICATION_FAILED, self::CURL_BAD_CA_FILE);
        $errors = array();
        foreach ($this->getCaFileCandidates(true) as $caFile) {
            $remaining = $this->remainingTime($deadline);
            $curl = curl_init();
            curl_setopt_array($curl, $this->getCurlOptions($uri));
            if (defined('CURLOPT_TIMEOUT_MS')) {
                curl_setopt($curl, CURLOPT_TIMEOUT_MS, (int) ceil($remaining * 1000));
            } else {
                curl_setopt($curl, CURLOPT_TIMEOUT, (int) ceil($remaining));
            }
            if ($caFile !== null) {
                curl_setopt($curl, CURLOPT_CAINFO, $caFile);
            }
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            $errorNumber = curl_errno($curl);
            curl_close($curl);
            if ($errorNumber === self::CURL_TIMEOUT || microtime(true) >= $deadline) {
                throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
            }
            if ($body === false) {
                $errors[] = $this->describeCaFile($caFile) . ': ' . $error;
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
            $remaining = $this->remainingTime($deadline);
            $warning = '';
            set_error_handler(function ($severity, $message) use (&$warning) {
                if ($warning === '') {
                    $warning = $message;
                }

                return true;
            }, E_WARNING);
            try {
                $fp = stream_socket_client(
                    'ssl://' . $host . ':' . $port,
                    $errno,
                    $errstr,
                    min(self::CONNECT_TIMEOUT, $remaining),
                    STREAM_CLIENT_CONNECT,
                    stream_context_create(array('ssl' => $this->getSslOptions($host, $caFile)))
                );
            } catch (Exception $exception) {
                restore_error_handler();
                throw $exception;
            } catch (Error $error) {
                restore_error_handler();
                throw $error;
            }
            restore_error_handler();
            if ($fp) {
                return $fp;
            }
            $error = $warning !== '' ? $warning : ($errstr !== '' ? $errstr : 'connection failed');
            $errors[] = $this->describeCaFile($caFile) . ': ' . $error;
            if (stripos($error . ' ' . $errstr, 'timed out') !== false || microtime(true) >= $deadline) {
                throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
            }
            if ($errno !== 0 || !preg_match('/certificate|cafile|CA file|verify locations|verify failed|peer CN/i', $error)) {
                break;
            }
        }

        throw $this->connectionFailure($errors);
    }

    private function connectionFailure(array $errors) {
        if ($errors === array()) {
            $errors[] = 'no CA bundle is configured or readable; set the caFile option';
        }

        return new WebToPayException(
            'Cannot establish a verified connection to the signing key service',
            WebToPayException::E_SERVICE,
            new Exception(implode('; ', $errors))
        );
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
