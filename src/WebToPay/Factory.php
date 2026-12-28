<?php

class WebToPay_Factory {

    const ENV_PRODUCTION = 'production';
    const ENV_SANDBOX = 'sandbox';

    /**
     * @var array
     */
    protected static $defaultConfiguration = array(
        'routes' => array(
            self::ENV_PRODUCTION => array(
                'publicKey'           => 'https://www.paysera.com/download/public.key',
                'payment'             => 'https://bank.paysera.com/pay/',
                'paymentMethodList'   => 'https://www.paysera.com/new/api/paymentMethods/',
                'smsAnswer'           => 'https://bank.paysera.com/psms/respond/',
                'callbackSigningKeys' => 'https://www.paysera.com/download/callback-signing-keys.json',
            ),
            self::ENV_SANDBOX => array(
                'publicKey'         => 'https://sandbox.paysera.com/download/public.key',
                'payment'           => 'https://sandbox.paysera.com/pay/',
                'paymentMethodList' => 'https://sandbox.paysera.com/new/api/paymentMethods/',
                'smsAnswer'         => 'https://sandbox.paysera.com/psms/respond/',
                'callbackSigningKeys' => 'https://sandbox.paysera.com/download/callback-signing-keys.json',
            ),
        )
    );

    /**
     * @var string
     */
    protected $environment;

    /**
     * @var array
     */
    protected $configuration;

    /**
     * @var WebToPay_WebClient
     */
    protected $webClient = null;

    /**
     * @var WebToPay_RequestBuilder
     */
    protected $requestBuilder = null;

    /**
     * @var WebToPay_SmsAnswerSender
     */
    protected $smsAnswerSender = null;

    /**
     * @var WebToPay_PaymentMethodListProvider
     */
    protected $paymentMethodListProvider = null;

    /**
     * @var WebToPay_Util
     */
    protected $util = null;

    /**
     * @var WebToPay_UrlBuilder
     */
    protected $urlBuilder = null;


    /**
     * Constructs object.
     * Configuration keys: projectId, password
     * They are required only when some object being created needs them,
     *     if they are not found at that moment - exception is thrown
     *
     * @param array $configuration
     */
    public function __construct(array $configuration = array()) {

        $this->configuration = array_replace_recursive(self::$defaultConfiguration, $configuration);
        $this->environment = self::ENV_PRODUCTION;
    }

    /**
     * @param $enableSandbox
     * @return self
     */
    public function useSandbox($enableSandbox)
    {
        $environment = $enableSandbox ? self::ENV_SANDBOX : self::ENV_PRODUCTION;
        if ($this->environment !== $environment) {
            $this->environment = $environment;
            $this->urlBuilder = null;
            $this->requestBuilder = null;
            $this->smsAnswerSender = null;
            $this->paymentMethodListProvider = null;
        }
        return $this;
    }

    public function validateAndParseData(array $query) {
        $signedOnly = $this->isSignedOnly();
        WebToPay_CallbackValidator::preflight($query, $signedOnly);
        if ($signedOnly) {
            unset($query['ss1']);
        }

        return $this->getCallbackValidator()->validateAndParseData($query);
    }

    /**
     * @return WebToPay_CallbackValidator
     *
     * @throws WebToPay_Exception_Configuration
     */
    public function getCallbackValidator() {
        if (!isset($this->configuration['projectId'])) {
            throw new WebToPay_Exception_Configuration('You have to provide project ID');
        }

        return new WebToPay_CallbackValidator(
            $this->configuration['projectId'],
            $this->getSigner(),
            $this->getUtil(),
            isset($this->configuration['password']) ? $this->configuration['password'] : null,
            $this->isSignedOnly()
        );
    }

    /**
     * @return boolean
     *
     * @throws WebToPay_Exception_Configuration
     */
    private function isSignedOnly() {
        if (array_key_exists('signed_only', $this->configuration)) {
            throw new WebToPay_Exception_Configuration('WebToPay_Factory expects the "signedOnly" option, not "signed_only"');
        }
        if (!array_key_exists('signedOnly', $this->configuration)) {
            return false;
        }
        if (!is_bool($this->configuration['signedOnly'])) {
            throw new WebToPay_Exception_Configuration('The option to accept only signed callbacks must be true or false');
        }

        return $this->configuration['signedOnly'];
    }

    /**
     * Creates or gets request builder instance
     *
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_RequestBuilder
     */
    public function getRequestBuilder() {
        if ($this->requestBuilder === null) {
            if (!isset($this->configuration['password'])) {
                throw new WebToPay_Exception_Configuration('You have to provide project password to sign request');
            }
            if (!isset($this->configuration['projectId'])) {
                throw new WebToPay_Exception_Configuration('You have to provide project ID');
            }
            $this->requestBuilder = new WebToPay_RequestBuilder(
                $this->configuration['projectId'],
                $this->configuration['password'],
                $this->getUtil(),
                $this->getUrlBuilder()
            );
        }
        return $this->requestBuilder;
    }

    /**
     * @return WebToPay_UrlBuilder
     */
    public function getUrlBuilder() {
        if ($this->urlBuilder === null) {
            $this->urlBuilder = new WebToPay_UrlBuilder(
                $this->configuration,
                $this->environment
            );
        }
        return $this->urlBuilder;
    }

    /**
     * Creates or gets SMS answer sender instance
     *
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_SmsAnswerSender
     */
    public function getSmsAnswerSender() {
        if ($this->smsAnswerSender === null) {
            if (!isset($this->configuration['password'])) {
                throw new WebToPay_Exception_Configuration('You have to provide project password');
            }
            $this->smsAnswerSender = new WebToPay_SmsAnswerSender(
                $this->configuration['password'],
                $this->getWebClient(),
                $this->getUrlBuilder()
            );
        }
        return $this->smsAnswerSender;
    }

    /**
     * Creates or gets payment list provider instance
     *
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_PaymentMethodListProvider
     */
    public function getPaymentMethodListProvider() {
        if ($this->paymentMethodListProvider === null) {
            if (!isset($this->configuration['projectId'])) {
                throw new WebToPay_Exception_Configuration('You have to provide project ID');
            }
            $this->paymentMethodListProvider = new WebToPay_PaymentMethodListProvider(
                $this->configuration['projectId'],
                $this->getWebClient(),
                $this->getUrlBuilder()

            );
        }
        return $this->paymentMethodListProvider;
    }

    /**
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_Sign_SignCheckerInterface
     *
     * @throws WebToPayException
     */
    protected function getSigner() {
        if (!function_exists('openssl_pkey_get_public')) {
            throw new WebToPay_Exception_Configuration(
                'The OpenSSL extension is required to check callback signatures'
            );
        }
        return $this->createSigner();
    }

    /**
     * @return WebToPay_Sign_SignCheckerInterface
     *
     * @throws WebToPayException
     */
    protected function createSigner() {
        $savedKeyListFile = $this->getCallbackSigningKeysFile();
        clearstatcache(true, $savedKeyListFile);
        if ($this->isCallbackSigningKeysFileConfigured() || is_file($savedKeyListFile)) {
            return $this->createSignerFromSavedKeyList($savedKeyListFile);
        }

        $signer = new WebToPay_Sign_DownloadedKeySignChecker(
            $this->getWebClient(),
            $this->getCallbackSigningKeysUrl(),
            $this->getUtil(),
            $this->createKeyCache()
        );
        if (!$this->isSignedOnly()) {
            $signer->loadKey();
        }

        return $signer;
    }

    /**
     * @return WebToPay_KeyCache|null
     */
    private function createKeyCache() {
        $directory = isset($this->configuration['keyCacheDirectory'])
            ? (string) $this->configuration['keyCacheDirectory']
            : '';

        return $directory === '' ? null : new WebToPay_KeyCache($directory);
    }

    /**
     * @param string $file
     *
     * @return WebToPay_Sign_SS4SignChecker
     *
     * @throws WebToPayException
     */
    protected function createSignerFromSavedKeyList($file) {
        $stream = @fopen($file, 'rb');
        $keyList = false;
        if ($stream !== false) {
            $metadata = fstat($stream);
            $keyList = @stream_get_contents($stream);
            fclose($stream);
        }
        if ($keyList === false) {
            clearstatcache(true, $file);
            $reason = is_file($file) ? 'File is unreadable' : 'File is missing or not a regular file';
            throw new WebToPay_Exception_Configuration(
                'Cannot read the saved callback signing key list',
                0,
                new Exception($reason)
            );
        }

        try {
            return WebToPay_Sign_SS4SignChecker::createFromKeyList(
                $keyList,
                $this->getUtil(),
                isset($metadata['mtime']) ? $metadata['mtime'] : null
            );
        } catch (WebToPayException $exception) {
            throw new WebToPay_Exception_Configuration('Invalid saved callback signing key list', 0, $exception);
        }
    }

    /**
     * @return string
     */
    protected function getCallbackSigningKeysFile() {
        if ($this->isCallbackSigningKeysFileConfigured()) {
            $production = $this->configuredKeyListPath('callbackSigningKeysFile');
            $sandbox = $this->configuredKeyListPath('sandboxCallbackSigningKeysFile');
            $file = $this->environment === self::ENV_SANDBOX ? $sandbox : $production;
            if ($file === '') {
                throw new WebToPay_Exception_Configuration('No saved key list configured for ' . $this->environment);
            }
            if ($production !== '' && $sandbox !== '') {
                clearstatcache(true, $production);
                clearstatcache(true, $sandbox);
                $productionPath = realpath($production);
                if ($production === $sandbox || ($productionPath !== false && $productionPath === realpath($sandbox))) {
                    throw new WebToPay_Exception_Configuration('Use different key list files for production and sandbox');
                }
            }

            return $file;
        }

        return WebToPay::LIBRARY_DIR . (
            $this->environment === self::ENV_SANDBOX
                ? '/callback-signing-keys-sandbox.json'
                : '/callback-signing-keys.json'
        );
    }

    private function configuredKeyListPath($option) {
        $path = isset($this->configuration[$option]) ? (string) $this->configuration[$option] : '';
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]+:#', $path) === 1) {
            throw new WebToPay_Exception_Configuration('The saved callback signing key list must be a local file path');
        }

        return $path;
    }

    protected function isCallbackSigningKeysFileConfigured() {
        return $this->configuredKeyListPath('callbackSigningKeysFile') !== ''
            || $this->configuredKeyListPath('sandboxCallbackSigningKeysFile') !== '';
    }

    /**
     * @return string
     */
    protected function getCallbackSigningKeysUrl() {
        $routes = $this->configuration['routes'][$this->environment];
        if (isset($routes['callbackSigningKeys'])) {
            return $routes['callbackSigningKeys'];
        }

        return self::$defaultConfiguration['routes'][$this->environment]['callbackSigningKeys'];
    }


    /**
     * Creates or gets web client instance
     *
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_WebClient
     */
    protected function getWebClient() {
        if ($this->webClient === null) {
            $this->webClient = new WebToPay_WebClient(
                isset($this->configuration['caFile']) ? (string) $this->configuration['caFile'] : null
            );
        }
        return $this->webClient;
    }

    /**
     * Creates or gets util instance
     *
     * @throws WebToPay_Exception_Configuration
     *
     * @return WebToPay_Util
     */
    protected function getUtil() {
        if ($this->util === null) {
            $this->util = new WebToPay_Util();
        }
        return $this->util;
    }
}
