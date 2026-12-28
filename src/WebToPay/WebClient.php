<?php

declare(strict_types=1);

/**
 * Simple web client
 */
class WebToPay_WebClient
{
    protected const KEY_DOWNLOAD_TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 30.0;

    private const KEY_CONNECT_TIMEOUT = 5.0;

    private ?float $keyDownloadDeadline = null;

    /**
     * @var array{resource, float}|null
     */
    private ?array $keyDownloadSocket = null;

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

        $this->keyDownloadDeadline = hrtime(true) / 1e9 + static::KEY_DOWNLOAD_TIMEOUT;
        try {
            $response = $this->request($uri, []);
        } finally {
            $this->keyDownloadDeadline = null;
        }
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
        $deadline = $this->keyDownloadDeadline;
        $this->keyDownloadDeadline = null;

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

        $connectTimeout = $deadline === null ? self::CONNECT_TIMEOUT : self::KEY_CONNECT_TIMEOUT;
        $fp = $this->openSocket($host, $port, $errno, $errstr, $connectTimeout);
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

        $this->keyDownloadSocket = $deadline === null ? $this->keyDownloadSocket : [$fp, $deadline];
        try {
            $content = $this->getContentFromSocket($fp, $out);
        } finally {
            $this->keyDownloadSocket = $deadline === null ? $this->keyDownloadSocket : null;
        }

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
        if ($this->keyDownloadSocket !== null && $this->keyDownloadSocket[0] === $fp) {
            return $this->getContentBeforeDeadline($fp, $out, $this->keyDownloadSocket[1]);
        }

        fwrite($fp, $out);
        $content = (string) stream_get_contents($fp);
        fclose($fp);

        return $content;
    }

    /**
     * @param resource $fp
     *
     * @throws WebToPayException
     */
    private function getContentBeforeDeadline($fp, string $out, float $deadline): string
    {
        try {
            while ($out !== '') {
                $this->setRemainingTimeout($fp, $deadline);
                $written = @fwrite($fp, $out);
                $this->checkTimeout($fp, $deadline);
                if (!$written) {
                    throw new WebToPayException('Cannot write HTTP request', WebToPayException::E_SERVICE);
                }
                $out = substr($out, $written);
            }

            $content = '';
            while (!stream_get_meta_data($fp)['eof']) {
                $this->setRemainingTimeout($fp, $deadline);
                $chunk = @fread($fp, 8192);
                $this->checkTimeout($fp, $deadline);
                if (($chunk === false || $chunk === '') && !stream_get_meta_data($fp)['eof']) {
                    throw new WebToPayException('Cannot read HTTP response', WebToPayException::E_SERVICE);
                }
                $content .= $chunk;
            }

            return $content;
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param resource $fp
     *
     * @throws WebToPayException
     */
    private function setRemainingTimeout($fp, float $deadline): void
    {
        $microseconds = (int) ceil($this->checkTimeout($fp, $deadline) * 1000000);
        stream_set_timeout($fp, intdiv($microseconds, 1000000), $microseconds % 1000000);
    }

    /**
     * @param resource $fp
     *
     * @throws WebToPayException
     */
    private function checkTimeout($fp, float $deadline): float
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0 || stream_get_meta_data($fp)['timed_out']) {
            throw new WebToPayException('Key download timed out', WebToPayException::E_SERVICE);
        }

        return $remaining;
    }
}
