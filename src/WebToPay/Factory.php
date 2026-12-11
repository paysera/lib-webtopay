<?php

/**
 * Creates objects. Also caches to avoid creating several instances of same objects
 */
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
     * @var WebToPay_CallbackValidator
     */
    protected $callbackValidator = null;

    /**
     * @var WebToPay_RequestBuilder
     */
    protected $requestBuilder = null;

    /**
     * @var WebToPay_Sign_SignCheckerInterface
     */
    protected $signer = null;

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

        $this->configuration = array_merge(self::$defaultConfiguration, $configuration);
        $this->environment = self::ENV_PRODUCTION;
    }

    /**
     * If passed true the factory will use sandbox when constructing URLs
     *
     * @param $enableSandbox
     * @return self
     */
    public function useSandbox($enableSandbox)
    {
        if ($enableSandbox) {
            $this->environment = self::ENV_SANDBOX;
        } else {
            $this->environment = self::ENV_PRODUCTION;
        }
        return $this;
    }

    /**
     * Creates or gets callback validator instance
     *
     * @return WebToPay_CallbackValidator
     *
     * @throws WebToPay_Exception_Configuration
     */
    public function getCallbackValidator() {
        if ($this->callbackValidator === null) {
            if (!isset($this->configuration['projectId'])) {
                throw new WebToPay_Exception_Configuration('You have to provide project ID');
            }

            $this->callbackValidator = new WebToPay_CallbackValidator(
                $this->configuration['projectId'],
                $this->getSigner(),
                $this->getUtil(),
                isset($this->configuration['password']) ? $this->configuration['password'] : null
            );
        }

        return $this->callbackValidator;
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
        if ($this->signer === null) {
            if (!function_exists('openssl_pkey_get_public')) {
                throw new WebToPay_Exception_Configuration(
                    'The OpenSSL extension is required to check callback signatures'
                );
            }
            $this->signer = $this->createSigner();
        }
        return $this->signer;
    }

    /**
     * @return WebToPay_Sign_SignCheckerInterface
     *
     * @throws WebToPayException
     */
    protected function createSigner() {
        $savedKeyListFile = $this->getCallbackSigningKeysFile();
        if ($this->isCallbackSigningKeysFileConfigured() || is_file($savedKeyListFile)) {
            return $this->createSignerFromSavedKeyList($savedKeyListFile);
        }

        $signer = WebToPay_Sign_SS4SignChecker::createFromKeyList(
            $this->getWebClient()->getKeyMaterial($this->getCallbackSigningKeysUrl()),
            $this->getUtil()
        );

        return $signer !== null ? $signer : $this->createLegacySigner();
    }

    /**
     * @param string $file
     *
     * @return WebToPay_Sign_SS4SignChecker
     *
     * @throws WebToPayException
     */
    protected function createSignerFromSavedKeyList($file) {
        $keyList = @file_get_contents($file);
        if ($keyList === false) {
            throw new WebToPayException('Cannot read the saved callback signing key list ' . $file);
        }

        $signer = WebToPay_Sign_SS4SignChecker::createFromKeyList($keyList, $this->getUtil());
        if ($signer === null) {
            throw new WebToPayException('The saved callback signing key list has no key: ' . $file);
        }

        return $signer;
    }

    /**
     * @return WebToPay_Sign_SS2SignChecker
     *
     * @throws WebToPayException
     */
    protected function createLegacySigner() {
        $publicKey = $this->getWebClient()->getKeyMaterial($this->getUrlBuilder()->buildForPublicKey());
        if (!$publicKey) {
            throw new WebToPayException('Cannot download public key from WebToPay website');
        }

        return new WebToPay_Sign_SS2SignChecker($publicKey, $this->getUtil());
    }

    /**
     * @return string
     */
    protected function getCallbackSigningKeysFile() {
        if ($this->isCallbackSigningKeysFileConfigured()) {
            $file = (string) $this->configuration['callbackSigningKeysFile'];
            if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]+:#', $file) === 1) {
                throw new WebToPay_Exception_Configuration(
                    'The saved callback signing key list must be a local file path: ' . $file
                );
            }

            return $file;
        }

        return WebToPay::LIBRARY_DIR . (
            $this->environment === self::ENV_SANDBOX
                ? '/callback-signing-keys-sandbox.json'
                : '/callback-signing-keys.json'
        );
    }

    /**
     * @return boolean
     */
    private function isCallbackSigningKeysFileConfigured() {
        return isset($this->configuration['callbackSigningKeysFile'])
            && (string) $this->configuration['callbackSigningKeysFile'] !== '';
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
