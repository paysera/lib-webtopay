<?php

class WebToPay_Sign_DownloadedKeySignChecker implements WebToPay_Sign_SignCheckerInterface {

    /**
     * @var WebToPay_WebClient
     */
    private $webClient;

    /**
     * @var string
     */
    private $uri;

    /**
     * @var WebToPay_Util
     */
    private $util;

    /**
     * @var WebToPay_KeyCache|null
     */
    private $cache;

    /**
     * @var string|null
     */
    private $downloadedKey;

    /**
     * @var integer
     */
    private $downloadedAt = 0;

    /**
     * @param WebToPay_WebClient $webClient
     * @param string $uri
     * @param WebToPay_Util $util
     * @param WebToPay_KeyCache|null $cache
     */
    public function __construct($webClient, $uri, WebToPay_Util $util, $cache = null) {
        $this->webClient = $webClient;
        $this->uri = $uri;
        $this->util = $util;
        $this->cache = $cache;
    }

    /**
     * @return string
     *
     * @throws WebToPayException
     */
    public function loadKey() {
        return $this->cache === null ? $this->loadIntoMemory() : $this->loadThroughCache();
    }

    public function checkSign(array $request) {
        if (WebToPay_Sign_SS4SignChecker::decodeSignature($request) === false) {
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

    /**
     * @return string
     */
    private function loadIntoMemory() {
        $age = time() - $this->downloadedAt;
        if ($this->downloadedKey === null || $age < 0 || $age >= WebToPay_KeyCache::LIFETIME) {
            $startedAt = time();
            $this->downloadedKey = null;
            $this->downloadedKey = $this->download();
            $this->downloadedAt = $startedAt;
        }

        return $this->downloadedKey;
    }

    /**
     * @return string
     */
    private function loadThroughCache() {
        $key = $this->cache->read($this->uri);
        if ($key === null || !$this->isUsable($key)) {
            $key = $this->cache->refresh($this->uri, $key, $this->createDownload());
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
     * @return Closure
     */
    private function createDownload() {
        return function () {
            return $this->download();
        };
    }

    /**
     * @return string
     */
    private function download() {
        $keyList = $this->webClient->getKeyMaterial($this->uri);
        $this->createChecker($keyList);

        return $keyList;
    }

    /**
     * @param string $keyList
     *
     * @return boolean
     */
    private function isUsable($keyList) {
        try {
            $this->createChecker($keyList);
        } catch (WebToPayException $exception) {
            return false;
        }

        return true;
    }

    /**
     * @param string $keyList
     *
     * @return WebToPay_Sign_SS4SignChecker
     */
    private function createChecker($keyList) {
        return WebToPay_Sign_SS4SignChecker::createFromKeyList($keyList, $this->util);
    }
}
