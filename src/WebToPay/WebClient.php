<?php

declare(strict_types=1);

/**
 * Simple web client
 */
class WebToPay_WebClient
{
    protected const REQUEST_TIMEOUT = 60;

    private const CONNECT_TIMEOUT = 30.0;

    protected const KEY_DOWNLOAD_TIMEOUT = 10;

    private const KEY_CONNECT_TIMEOUT = 5.0;

    private ?float $requestDeadline = null;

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
        return $this->request($uri, $queryData, false)['content'];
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

        $response = $this->request($uri, [], true);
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
    private function request(string $uri, array $queryData, bool $keyDownload): array
    {
        if (count($queryData) > 0) {
            $uri .= strpos($uri, '?') === false ? '?' : '&';
            $uri .= http_build_query($queryData, '', '&');
        }
        $url = parse_url($uri);
        $secure = strtolower($url['scheme'] ?? '') === 'https';
        $host = $url['host'] ?? '';
        $port = $url['port'] ?? ($secure ? 443 : 80);
        $authority = $host . (isset($url['port']) ? ':' . $port : '');

        $errorCode = $keyDownload ? WebToPayException::E_SERVICE : WebToPayException::E_INVALID;
        $deadline = hrtime(true) / 1e9 + ($keyDownload ? static::KEY_DOWNLOAD_TIMEOUT : static::REQUEST_TIMEOUT);
        $connectTimeout = $keyDownload ? self::KEY_CONNECT_TIMEOUT : self::CONNECT_TIMEOUT;
        $fp = $this->openSocket(($secure ? 'ssl://' : '') . $host, $port, $errno, $errstr, $connectTimeout);
        if (!$fp) {
            throw new WebToPayException(sprintf('Cannot connect to %s', $uri), $errorCode);
        }

        $data = ($url['path'] ?? '') . (isset($url['query']) ? '?' . $url['query'] : '');
        $out = "GET $data HTTP/1.0\r\nHost: $authority\r\nConnection: Close\r\n\r\n";

        $this->requestDeadline = $deadline;
        $content = $this->getContentFromSocket($fp, $out);

        $parts = explode("\r\n\r\n", $content, 2);
        if (count($parts) < 2) {
            throw new WebToPayException(
                sprintf('Cannot read response from %s', $uri),
                $errorCode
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
        return @fsockopen($host, $port, $errno, $errstr, $timeout);
    }

    /**
     * @param resource $fp
     * @param string $out
     *
     * @return string
     */
    protected function getContentFromSocket($fp, string $out): string
    {
        $this->requestDeadline ??= hrtime(true) / 1e9 + static::REQUEST_TIMEOUT;
        try {
            while ($out !== '') {
                $this->setRemainingTimeout($fp);
                $written = @fwrite($fp, $out);
                $this->checkTimeout($fp);
                if (!$written) {
                    throw new WebToPayException('Cannot write HTTP request', WebToPayException::E_SERVICE);
                }
                $out = substr($out, $written);
            }

            $content = '';
            while (!feof($fp)) {
                $this->setRemainingTimeout($fp);
                $chunk = @fread($fp, 8192);
                $this->checkTimeout($fp);
                if ($chunk === false || ($chunk === '' && !feof($fp))) {
                    throw new WebToPayException('Cannot read HTTP response', WebToPayException::E_SERVICE);
                }
                $content .= $chunk;
            }

            return $content;
        } finally {
            $this->requestDeadline = null;
            fclose($fp);
        }
    }

    private function setRemainingTimeout($fp): void
    {
        $remaining = $this->checkTimeout($fp);
        $microseconds = (int) ceil($remaining * 1000000);
        if (!stream_set_timeout($fp, intdiv($microseconds, 1000000), $microseconds % 1000000)) {
            throw new WebToPayException('Cannot set HTTP timeout', WebToPayException::E_SERVICE);
        }
    }

    private function checkTimeout($fp): float
    {
        $remaining = $this->requestDeadline - hrtime(true) / 1e9;
        if ($remaining <= 0 || stream_get_meta_data($fp)['timed_out']) {
            throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
        }

        return $remaining;
    }
}
