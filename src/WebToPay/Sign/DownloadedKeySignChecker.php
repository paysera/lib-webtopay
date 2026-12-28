<?php

declare(strict_types=1);

/**
 * @since 4.0.0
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
        if (WebToPay_Sign_SS4SignChecker::decodeSignature($request, $this->util) === '') {
            return false;
        }

        $key = $this->loadKey();
        try {
            return $this->createChecker($key)->checkSign($request);
        } catch (WebToPayException $exception) {
            if ($this->cache === null) {
                throw $exception;
            }
            $newKey = $this->cache->refresh($this->uri, $key, $this->createDownload());
            if ($newKey === null) {
                throw $exception;
            }

            return $this->createChecker($newKey)->checkSign($request);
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
        $keyList = $this->webClient->getKeyMaterial($this->uri);
        $this->createChecker($keyList);

        return $keyList;
    }

    private function isUsable(string $keyList): bool
    {
        try {
            $this->createChecker($keyList);
        } catch (WebToPayException $exception) {
            return false;
        }

        return true;
    }

    private function createChecker(string $keyList): WebToPay_Sign_SS4SignChecker
    {
        return WebToPay_Sign_SS4SignChecker::createFromKeyList($keyList, $this->util);
    }
}
