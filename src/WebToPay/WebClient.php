<?php

/**
 * Simple web client
 */
class WebToPay_WebClient {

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
        $port = isset($url['port']) ? $url['port'] : 443;
        $path = (isset($url['path']) ? $url['path'] : '/') . (isset($url['query']) ? '?' . $url['query'] : '');

        $fp = $this->connectVerified($url['host'], $port);
        stream_set_timeout($fp, 30);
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
     * @param string $host
     * @param integer $port
     *
     * @return resource
     *
     * @throws WebToPayException
     */
    protected function connectVerified($host, $port) {
        foreach ($this->getCaFileCandidates() as $caFile) {
            $fp = @stream_socket_client(
                'ssl://' . $host . ':' . $port,
                $errno,
                $errstr,
                30,
                STREAM_CLIENT_CONNECT,
                stream_context_create(array('ssl' => $this->getSslOptions($host, $caFile)))
            );
            if ($fp) {
                return $fp;
            }
        }

        throw new WebToPayException(
            sprintf('Cannot connect to %s with a verified certificate', $host),
            WebToPayException::E_INVALID
        );
    }

    /**
     * @return array
     */
    protected function getCaFileCandidates() {
        if (PHP_VERSION_ID >= 50600) {
            return array(null);
        }

        return array_values(array_unique(array_filter(array(
            ini_get('openssl.cafile'),
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ))));
    }
}
