<?php

class WebToPay_KeyCache {

    const LIFETIME = 300;

    const REFRESH_INTERVAL = 30;

    const LOCK_WAIT = 2;

    const LOCK_POLL_MICROSECONDS = 50000;

    /**
     * @var string
     */
    private $directory;

    /**
     * @param string $directory
     */
    public function __construct($directory) {
        $this->directory = $directory;
    }

    /**
     * @param string $uri
     *
     * @return string|null
     */
    public function read($uri) {
        $file = $this->getFile($uri);
        $content = is_file($file) ? @file_get_contents($file) : false;
        list($savedAt, $key) = explode("\n", (string) $content, 2) + array('', '');

        return $key !== '' && $this->isWithin($savedAt, self::LIFETIME) ? $key : null;
    }

    /**
     * @param string $uri
     * @param string|null $rejectedKey
     * @param Closure $download
     *
     * @return string|null
     *
     * @throws WebToPayException
     */
    public function refresh($uri, $rejectedKey, Closure $download) {
        $lock = $this->openLock($uri);
        try {
            $key = $this->acquire($lock, $rejectedKey === null ? self::LOCK_WAIT : 0)
                ? $this->refreshLocked($lock, $uri, $rejectedKey, $download)
                : null;
        } catch (Exception $exception) {
            fclose($lock);
            throw $exception;
        } catch (Throwable $error) {
            fclose($lock);
            throw $error;
        }
        fclose($lock);

        return $key;
    }

    /**
     * @param resource $lock
     * @param string $uri
     * @param string|null $rejectedKey
     * @param Closure $download
     *
     * @return string|null
     */
    private function refreshLocked($lock, $uri, $rejectedKey, Closure $download) {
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
    }

    /**
     * @param string $uri
     *
     * @return resource
     */
    private function openLock($uri) {
        $lock = is_dir($this->directory) ? @fopen($this->getFile($uri) . '.lock', 'c+b') : false;
        if ($lock === false) {
            throw $this->createStorageException();
        }

        return $lock;
    }

    /**
     * @param resource $lock
     * @param integer $wait
     *
     * @return boolean
     */
    private function acquire($lock, $wait) {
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
     * @param string $startedAt
     */
    private function recordAttempt($lock, $startedAt) {
        $recorded = ftruncate($lock, 0)
            && rewind($lock)
            && @fwrite($lock, $startedAt) === strlen($startedAt)
            && fflush($lock);
        if (!$recorded) {
            throw $this->createStorageException();
        }
    }

    /**
     * @param string $uri
     * @param string $content
     */
    private function save($uri, $content) {
        $file = $this->getFile($uri);
        $temporaryFile = $file . '.tmp';
        if (@file_put_contents($temporaryFile, $content) !== strlen($content)
            || !@rename($temporaryFile, $file)
        ) {
            throw $this->createStorageException();
        }
    }

    /**
     * @param string $uri
     *
     * @return string
     */
    private function getFile($uri) {
        return $this->directory . '/signing-key-' . hash('sha256', $uri) . '.cache';
    }

    /**
     * @param string $timestamp
     * @param integer $seconds
     *
     * @return boolean
     */
    private function isWithin($timestamp, $seconds) {
        $age = time() - (int) $timestamp;

        return $age >= 0 && $age < $seconds;
    }

    /**
     * @return WebToPay_Exception_Configuration
     */
    private function createStorageException() {
        return new WebToPay_Exception_Configuration('Cannot write to the key cache directory');
    }
}
