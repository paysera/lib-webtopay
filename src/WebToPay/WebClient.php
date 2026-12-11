<?php

/**
 * Simple web client
 */
class WebToPay_WebClient {

    const CONNECT_TIMEOUT = 10;

    const KEY_DOWNLOAD_TIMEOUT = 20;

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

    /**
     * Gets page contents by specified URI. Adds query data if provided to the URI
     * Ignores status code of the response and header fields
     *
     * @param string $uri
     * @param array  $queryData
     *
     * @return string
     *
     * @throws WebToPayException
     */
    public function get($uri, array $queryData = array()) {
        if (count($queryData) > 0) {
            $uri .= strpos($uri, '?') === false ? '?' : '&';
            $uri .= http_build_query($queryData, '', '&');
        }
        $url = parse_url($uri);
        if ('https' == $url['scheme']) {
            $host = 'ssl://'.$url['host'];
            $port = 443;
        } else {
            $host = $url['host'];
            $port = 80;
        }

        $fp = fsockopen($host, $port, $errno, $errstr, 30);
        if (!$fp) {
            throw new WebToPayException(sprintf('Cannot connect to %s', $uri), WebToPayException::E_INVALID);
        }

        if(isset($url['query'])) {
            $data = $url['path'].'?'.$url['query'];
        } else {
            $data = $url['path'];
        }

        $out = "GET " . $data . " HTTP/1.0\r\n";
        $out .= "Host: ".$url['host']."\r\n";
        $out .= "Connection: Close\r\n\r\n";

        $content = '';

        fwrite($fp, $out);
        while (!feof($fp)) $content .= fgets($fp, 8192);
        fclose($fp);

        list($header, $content) = explode("\r\n\r\n", $content, 2);

        return trim($content);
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
            throw new WebToPay_Exception_Configuration('Callback signing keys are fetched only over https: ' . $uri);
        }

        if ($this->usesCurl()) {
            return $this->getKeyMaterialWithCurl($uri);
        }

        $port = isset($url['port']) ? $url['port'] : 443;
        $path = (isset($url['path']) ? $url['path'] : '/') . (isset($url['query']) ? '?' . $url['query'] : '');

        $deadline = time() + self::KEY_DOWNLOAD_TIMEOUT;
        $fp = $this->connectVerified($url['host'], $port, $deadline);
        stream_set_timeout($fp, max(1, $deadline - time()));
        fwrite($fp, "GET " . $path . " HTTP/1.0\r\nHost: " . $url['host'] . "\r\nConnection: Close\r\n\r\n");
        $response = stream_get_contents($fp);
        fclose($fp);

        return $this->parseKeyMaterialResponse($response, $uri);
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
        if (count($parts) !== 2 || !preg_match('#^HTTP/1\.[01] 200\b#', $parts[0])) {
            throw new WebToPayException(sprintf('Unexpected answer from %s', $uri), WebToPayException::E_INVALID);
        }

        return trim($parts[1]);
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
            CURLOPT_TIMEOUT => self::KEY_DOWNLOAD_TIMEOUT,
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
        $deadline = time() + self::KEY_DOWNLOAD_TIMEOUT;
        $errors = array();
        foreach ($this->getCaFileCandidates(true) as $caFile) {
            if ($deadline - time() <= 0) {
                $errors[] = $this->describeCaFile($caFile) . ': not tried, the download time ran out';
                break;
            }
            $curl = curl_init();
            curl_setopt_array($curl, $this->getCurlOptions($uri));
            curl_setopt($curl, CURLOPT_TIMEOUT, $deadline - time());
            if ($caFile !== null) {
                curl_setopt($curl, CURLOPT_CAINFO, $caFile);
            }
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            $errorNumber = curl_errno($curl);
            curl_close($curl);
            if ($body === false) {
                $errors[] = $this->describeCaFile($caFile) . ': ' . $error;
                if (in_array($errorNumber, $this->getCurlNetworkErrors(), true)) {
                    break;
                }
                continue;
            }
            if ($status !== 200) {
                throw new WebToPayException(sprintf('Unexpected answer from %s', $uri), WebToPayException::E_INVALID);
            }

            return trim($body);
        }

        throw new WebToPayException(
            sprintf('Cannot connect to %s with a verified certificate: %s', $uri, implode('; ', $errors)),
            WebToPayException::E_INVALID
        );
    }

    /**
     * @param string $host
     * @param integer $port
     * @param integer $deadline
     *
     * @return resource
     *
     * @throws WebToPayException
     */
    protected function connectVerified($host, $port, $deadline) {
        $errors = array();
        foreach ($this->getCaFileCandidates(PHP_VERSION_ID >= 50600) as $caFile) {
            if ($deadline - time() <= 0) {
                $errors[] = $this->describeCaFile($caFile) . ': not tried, the download time ran out';
                break;
            }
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
                    min(self::CONNECT_TIMEOUT, $deadline - time()),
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
            if ($errno !== 0 || stripos($error . ' ' . $errstr, 'getaddrinfo') !== false) {
                break;
            }
        }
        if ($errors === array()) {
            $errors[] = 'no CA bundle is configured or readable; set the caFile option';
        }

        throw new WebToPayException(
            sprintf('Cannot connect to %s with a verified certificate: %s', $host, implode('; ', $errors)),
            WebToPayException::E_INVALID
        );
    }

    /**
     * @return array
     */
    protected function getCurlNetworkErrors() {
        return array(6, 7, 28);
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
