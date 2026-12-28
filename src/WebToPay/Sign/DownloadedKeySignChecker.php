<?php

declare(strict_types=1);

/**
 * @since 3.2.0
 */
class WebToPay_Sign_DownloadedKeySignChecker implements WebToPay_Sign_SignCheckerInterface
{
    private WebToPay_WebClient $webClient;

    private string $uri;

    private WebToPay_Util $util;

    private ?WebToPay_KeyCache $cache;

    private ?string $downloadedKey = null;

    private int $downloadedAt = 0;

    public function __construct(
        WebToPay_WebClient $webClient,
        string $uri,
        WebToPay_Util $util,
        ?WebToPay_KeyCache $cache = null
    ) {
        $this->webClient = $webClient;
        $this->uri = $uri;
        $this->util = $util;
        $this->cache = $cache;
    }

    /**
     * @throws WebToPayException
     */
    public function loadKey(): string
    {
        return $this->cache === null ? $this->loadIntoMemory() : $this->loadThroughCache($this->cache);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @throws WebToPayException
     */
    public function checkSign(array $request): bool
    {
        $this->requireSignedData($request);

        $key = $this->loadKey();
        $failure = null;
        try {
            if ($this->createChecker($key)->checkSign($request)) {
                return true;
            }
        } catch (WebToPay_Exception_Callback $exception) {
            $failure = $exception;
        }

        $newKey = $this->cache === null
            ? null
            : $this->cache->refresh($this->uri, $key, $this->createDownload());
        if ($newKey !== null && $newKey !== $key) {
            return $this->createChecker($newKey)->checkSign($request);
        }
        if ($failure !== null) {
            throw $failure;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @throws WebToPay_Exception_Callback
     */
    private function requireSignedData(array $request): void
    {
        if (
            !is_string($request['data'] ?? null)
            || $request['data'] === ''
            || WebToPay_Sign_SSOpenSslSignChecker::findSignatureField($request) === null
        ) {
            throw new WebToPay_Exception_Callback('Not enough parameters in callback. Possible version mismatch');
        }
    }

    private function loadIntoMemory(): string
    {
        $age = time() - $this->downloadedAt;
        if ($this->downloadedKey === null || $age < 0 || $age >= WebToPay_KeyCache::LIFETIME) {
            $startedAt = time();
            $this->downloadedKey = null;
            $this->downloadedKey = $this->download();
            $this->downloadedAt = $startedAt;
        }

        return $this->downloadedKey;
    }

    private function loadThroughCache(WebToPay_KeyCache $cache): string
    {
        $key = $cache->read($this->uri);
        if ($key === null || !$this->isUsable($key)) {
            $key = $cache->refresh($this->uri, $key, $this->createDownload());
        }
        if ($key === null) {
            throw new WebToPayException(
                'No current callback signing key. The last download failed or is still running.',
                WebToPayException::E_SERVICE
            );
        }

        return $key;
    }

    /**
     * @return Closure(): string
     */
    private function createDownload(): Closure
    {
        return function (): string {
            return $this->download();
        };
    }

    private function download(): string
    {
        $publicKey = $this->webClient->getKeyMaterial($this->uri);
        if (!$this->isUsable($publicKey)) {
            throw new WebToPayException('Cannot download public key from WebToPay website');
        }

        return $publicKey;
    }

    private function isUsable(string $publicKey): bool
    {
        return strpos($publicKey, '-----BEGIN ') === 0 && openssl_pkey_get_public($publicKey) !== false;
    }

    private function createChecker(string $publicKey): WebToPay_Sign_SSOpenSslSignChecker
    {
        return new WebToPay_Sign_SSOpenSslSignChecker($publicKey, $this->util);
    }
}
