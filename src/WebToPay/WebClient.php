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

    /**
     * Gets page contents by specified URI. Adds query data if provided to the URI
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
                sprintf('Signing keys are downloaded only over https: %s', $this->diagnosticUri($uri))
            );
        }

        $response = $this->request($uri, [], true);
        if (preg_match('#^HTTP/\d+(?:\.\d+)? +200\b#', $response['header']) !== 1) {
            throw new WebToPayException(
                sprintf('%s did not answer HTTP 200: %s', $this->diagnosticUri($uri), strtok($response['header'], "\r\n")),
                WebToPayException::E_SERVICE
            );
        }

        return $response['content'];
    }

    private function diagnosticUri(string $uri): string
    {
        $uri = substr($uri, 0, strcspn($uri, '?#'));

        return preg_replace('~^((?:[^/]*:)?//)[^/]*@~', '$1', $uri);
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

        $deadline = hrtime(true) / 1e9 + ($keyDownload ? static::KEY_DOWNLOAD_TIMEOUT : static::REQUEST_TIMEOUT);
        $connectTimeout = $keyDownload ? self::KEY_CONNECT_TIMEOUT : self::CONNECT_TIMEOUT;
        $fp = $this->openSocket(($secure ? 'ssl://' : '') . $host, $port, $errno, $errstr, $connectTimeout);
        if (!$fp) {
            throw new WebToPayException(
                sprintf('Cannot connect to %s (%d): %s', $this->diagnosticUri($uri), $errno, $errstr ?: 'Unknown error'),
                WebToPayException::E_SERVICE
            );
        }

        $data = ($url['path'] ?? '') . (isset($url['query']) ? '?' . $url['query'] : '');
        $out = "GET $data HTTP/1.0\r\nHost: $authority\r\nConnection: Close\r\n\r\n";

        if (is_resource($fp)) {
            stream_context_set_option($fp, 'webtopay', 'deadline', $deadline);
        }
        try {
            $content = $this->getContentFromSocket($fp, $out);
        } catch (WebToPayException $e) {
            throw new WebToPayException($e->getMessage() . ' (' . $authority . ')', WebToPayException::E_SERVICE, $e);
        }

        $parts = explode("\r\n\r\n", $content, 2);
        if (count($parts) < 2) {
            throw new WebToPayException(
                sprintf('Cannot read response from %s', $this->diagnosticUri($uri)),
                WebToPayException::E_SERVICE
            );
        }

        [$header, $content] = $parts;
        $length = $this->contentLength($header);
        if ($length !== null && $length !== strlen($content)) {
            throw new WebToPayException('Incorrect HTTP response length from ' . $authority, WebToPayException::E_SERVICE);
        }

        return ['header' => $header, 'content' => trim($content)];
    }

    private function contentLength(string $header): ?int
    {
        return preg_match('/^Content-Length:[ \t]*(\d+)[ \t]*\r?$/im', $header, $matches)
            ? (int) $matches[1]
            : null;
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
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (strpos($message, 'fsockopen(') !== 0) {
                return false;
            }
            $warnings[] = $message;

            return true;
        }, E_WARNING);
        try {
            $fp = fsockopen($host, $port, $errno, $errstr, $timeout);
        } finally {
            restore_error_handler();
        }
        if (!$fp && $warnings !== []) {
            $errstr = str_replace(["\r", "\n"], ' ', implode(' ', array_unique($warnings)));
        }

        return $fp;
    }

    private function socketWarning(string $operation): string
    {
        $error = error_get_last();
        if (($error['file'] ?? '') !== __FILE__ || strpos($error['message'], $operation . '(') !== 0) {
            return '';
        }

        return $error['message'];
    }

    /**
     * @param resource $fp
     * @param string $out
     *
     * @return string
     */
    protected function getContentFromSocket($fp, string $out): string
    {
        $deadline = stream_context_get_options($fp)['webtopay']['deadline'] ?? hrtime(true) / 1e9 + static::REQUEST_TIMEOUT;
        try {
            while ($out !== '') {
                $this->setRemainingTimeout($fp, $deadline);
                $written = @fwrite($fp, $out);
                $this->checkTimeout($fp, $deadline);
                if (!$written) {
                    throw new WebToPayException(
                        rtrim('Cannot write HTTP request: ' . $this->socketWarning('fwrite'), ': '),
                        WebToPayException::E_SERVICE
                    );
                }
                $out = substr($out, $written);
            }

            $content = '';
            $headerEnd = false;
            $bodyLength = null;
            while (!stream_get_meta_data($fp)['eof']) {
                $this->setRemainingTimeout($fp, $deadline);
                $chunk = @fread($fp, 8192);
                $this->checkTimeout($fp, $deadline);
                if ($chunk === false || $chunk === '') {
                    if (stream_get_meta_data($fp)['eof']) {
                        break;
                    }
                    throw new WebToPayException(
                        rtrim('Cannot read HTTP response: ' . $this->socketWarning('fread'), ': '),
                        WebToPayException::E_SERVICE
                    );
                }
                $offset = max(0, strlen($content) - 3);
                $content .= $chunk;
                if ($headerEnd === false) {
                    $headerEnd = strpos($content, "\r\n\r\n", $offset);
                    if ($headerEnd === false) {
                        continue;
                    }
                    $bodyLength = $this->contentLength(substr($content, 0, $headerEnd));
                }
                if ($bodyLength !== null && strlen($content) - $headerEnd - 4 >= $bodyLength) {
                    break;
                }
            }

            return $content;
        } finally {
            fclose($fp);
        }
    }

    private function setRemainingTimeout($fp, float $deadline): void
    {
        $remaining = $this->checkTimeout($fp, $deadline);
        $microseconds = (int) ceil($remaining * 1000000);
        if (!stream_set_timeout($fp, intdiv($microseconds, 1000000), $microseconds % 1000000)) {
            throw new WebToPayException('Cannot set HTTP timeout', WebToPayException::E_SERVICE);
        }
    }

    private function checkTimeout($fp, float $deadline): float
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0 || stream_get_meta_data($fp)['timed_out']) {
            throw new WebToPayException('HTTP request timed out', WebToPayException::E_SERVICE);
        }

        return $remaining;
    }
}
