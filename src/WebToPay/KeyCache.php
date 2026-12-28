<?php

declare(strict_types=1);

/**
 * @since 4.0.0
 */
class WebToPay_KeyCache
{
    public const LIFETIME = 300;

    public const REFRESH_INTERVAL = 30;

    private const LOCK_WAIT = 2.0;

    private const LOCK_POLL_MICROSECONDS = 50000;

    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    public function read(string $uri): ?string
    {
        $file = $this->getFile($uri);
        $content = is_file($file) ? @file_get_contents($file) : false;
        [$savedAt, $key] = explode("\n", (string) $content, 2) + ['', ''];

        return $key !== '' && $this->isWithin($savedAt, self::LIFETIME) ? $key : null;
    }

    /**
     * @param callable(): string $download
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function refresh(string $uri, ?string $rejectedKey, callable $download): ?string
    {
        $lock = $this->openLock($uri);
        try {
            if (!$this->acquire($lock, $rejectedKey === null ? self::LOCK_WAIT : 0.0)) {
                return null;
            }
            $key = $this->read($uri);
            if ($key !== null && $key !== $rejectedKey) {
                return $key;
            }
            if ($this->isWithin((string) stream_get_contents($lock), self::REFRESH_INTERVAL)) {
                return null;
            }

            $startedAt = (string) time();
            $this->recordAttempt($lock, $startedAt);
            $key = $download();
            $this->save($uri, $startedAt . "\n" . $key);

            return $key;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return resource
     *
     * @throws WebToPay_Exception_Configuration
     */
    private function openLock(string $uri)
    {
        $lock = is_dir($this->directory) ? @fopen($this->getFile($uri) . '.lock', 'c+b') : false;
        if ($lock === false) {
            throw $this->createStorageException();
        }

        return $lock;
    }

    /**
     * @param resource $lock
     */
    private function acquire($lock, float $wait): bool
    {
        $deadline = microtime(true) + $wait;
        while (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            if (microtime(true) >= $deadline) {
                if ($wait > 0 && !$wouldBlock) {
                    throw $this->createStorageException();
                }

                return false;
            }
            usleep(self::LOCK_POLL_MICROSECONDS);
        }

        return true;
    }

    /**
     * @param resource $lock
     *
     * @throws WebToPay_Exception_Configuration
     */
    private function recordAttempt($lock, string $startedAt): void
    {
        $recorded = ftruncate($lock, 0)
            && rewind($lock)
            && @fwrite($lock, $startedAt) === strlen($startedAt)
            && fflush($lock);
        if (!$recorded) {
            throw $this->createStorageException();
        }
    }

    /**
     * @throws WebToPay_Exception_Configuration
     */
    private function save(string $uri, string $content): void
    {
        $file = $this->getFile($uri);
        $temporaryFile = $file . '.tmp';
        if (
            @file_put_contents($temporaryFile, $content) !== strlen($content)
            || !@rename($temporaryFile, $file)
        ) {
            throw $this->createStorageException();
        }
    }

    private function getFile(string $uri): string
    {
        return $this->directory . '/signing-key-' . hash('sha256', $uri) . '.cache';
    }

    private function isWithin(string $timestamp, int $seconds): bool
    {
        $age = time() - (int) $timestamp;

        return $age >= 0 && $age < $seconds;
    }

    private function createStorageException(): WebToPay_Exception_Configuration
    {
        return new WebToPay_Exception_Configuration('Cannot write to the key cache directory');
    }
}
