<?php

declare(strict_types=1);

/**
 * Simple web client
 */
class WebToPay_WebClient
{
    /**
     * Gets page contents by specified URI. Adds query data if provided to the URI
     * Ignores status code of the response and header fields
     *
     * @param string $uri
     * @param array<string, mixed> $queryData
     *
     * @return string
     * @throws WebToPayException
     */
    public function get(string $uri, array $queryData = []): string
    {
        return $this->request($uri, $queryData)['content'];
    }

    /**
     * @throws WebToPay_Exception_Configuration
     * @throws WebToPayException
     */
    public function getKeyMaterial(string $uri): string
    {
        $url = parse_url($uri);
        if (!is_array($url) || strtolower($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') === '') {
            throw new WebToPay_Exception_Configuration(
                sprintf('Signing keys are downloaded only over https: %s', $uri)
            );
        }

        $response = $this->request($uri, []);
        if (preg_match('#^HTTP/\d+(?:\.\d+)? +200\b#', $response['header']) !== 1) {
            throw new WebToPayException(
                sprintf('%s did not answer HTTP 200: %s', $uri, strtok($response['header'], "\r\n")),
                WebToPayException::E_SERVICE
            );
        }

        return $response['content'];
    }

    /**
     * @param array<string, mixed> $queryData
     *
     * @return array{header: string, content: string}
     * @throws WebToPayException
     */
    protected function request(string $uri, array $queryData): array
    {
        if (count($queryData) > 0) {
            $uri .= strpos($uri, '?') === false ? '?' : '&';
            $uri .= http_build_query($queryData, '', '&');
        }
        $url = parse_url($uri);
        if ('https' === strtolower($url['scheme'] ?? '')) {
            $host = 'ssl://' . ($url['host'] ?? '');
            $port = 443;
        } else {
            $host = $url['host'] ?? '';
            $port = 80;
        }

        $fp = $this->openSocket($host, $port, $errno, $errstr, 30);
        if (!$fp) {
            throw new WebToPayException(sprintf('Cannot connect to %s', $uri), WebToPayException::E_INVALID);
        }

        if(isset($url['query'])) {
            $data = ($url['path'] ?? '') . '?' . $url['query'];
        } else {
            $data = ($url['path'] ?? '');
        }

        $out = "GET " . $data . " HTTP/1.0\r\n";
        $out .= "Host: " . ($url['host'] ?? '') . "\r\n";
        $out .= "Connection: Close\r\n\r\n";

        $content = $this->getContentFromSocket($fp, $out);

        $parts = explode("\r\n\r\n", $content, 2);
        if (count($parts) < 2) {
            throw new WebToPayException(
                sprintf('Cannot read response from %s', $uri),
                WebToPayException::E_INVALID
            );
        }

        [$header, $content] = $parts;

        return ['header' => $header, 'content' => trim($content)];
    }

    /**
     * @param string $host
     * @param int $port
     * @param int $errno
     * @param string $errstr
     * @param float $timeout
     * @return false|resource
     */
    protected function openSocket(string $host, int $port, &$errno, &$errstr, float $timeout = 30)
    {
        return fsockopen($host, $port, $errno, $errstr, $timeout);
    }

    /**
     * @param resource $fp
     * @param string $out
     *
     * @return string
     */
    protected function getContentFromSocket($fp, string $out): string
    {
        fwrite($fp, $out);
        $content = (string) stream_get_contents($fp);
        fclose($fp);

        return $content;
    }
}
