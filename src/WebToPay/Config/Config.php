<?php

declare(strict_types=1);

/**
 * Initializes configurations for WebToPay and WebToPay_Factory
 *
 * @since 3.1.0
 */
class WebToPay_Config
{
    public const PRODUCTION = 'production';

    public const SANDBOX = 'sandbox';

    public const PARAM_PROJECT_ID = 'projectId';

    public const PARAM_PASSWORD = 'password';

    public const PARAM_PAY_URL = 'payUrl';

    public const PARAM_PAYSERA_PAY_URL = 'payseraPayUrl';

    public const PARAM_XML_URL = 'xmlUrl';

    public const PARAM_ROUTES = 'routes';

    public const PARAM_SIGNED_ONLY = 'signedOnly';

    public const PARAM_KEY_CACHE_DIRECTORY = 'keyCacheDirectory';

    protected const ENV_VAR_PAY_URL = 'PAY_URL';

    protected const ENV_VAR_PAYSERA_PAY_URL = 'PAYSERA_PAY_URL';

    protected const ENV_VAR_XML_URL = 'XML_URL';

    protected const ENV_VAR_KEY_CACHE_DIRECTORY = 'KEY_CACHE_DIRECTORY';

    protected const PARAMS_TO_ENV_VARS_MAP = [
        self::PARAM_PROJECT_ID => null,
        self::PARAM_PASSWORD => null,
        self::PARAM_PAY_URL => self::ENV_VAR_PAY_URL,
        self::PARAM_PAYSERA_PAY_URL => self::ENV_VAR_PAYSERA_PAY_URL,
        self::PARAM_XML_URL => self::ENV_VAR_XML_URL,
        self::PARAM_KEY_CACHE_DIRECTORY => self::ENV_VAR_KEY_CACHE_DIRECTORY,
    ];

    protected const DEFAULT_VALUES = [
        self::PARAM_PROJECT_ID => null,
        self::PARAM_PASSWORD => null,
        self::PARAM_PAY_URL => 'https://bank.paysera.com/pay/',
        self::PARAM_PAYSERA_PAY_URL => 'https://bank.paysera.com/pay/',
        self::PARAM_XML_URL => 'https://www.paysera.com/payment-methods/',
        self::PARAM_KEY_CACHE_DIRECTORY => null,
    ];

    protected const DEFAULT_ROUTES = [
        self::PRODUCTION => [
            WebToPay_Routes::ROUTE_PUBLIC_KEY => 'https://www.paysera.com/download/public.key',
            WebToPay_Routes::ROUTE_PAYMENT => 'https://bank.paysera.com/pay/',
            WebToPay_Routes::ROUTE_PAYMENT_METHOD_LIST => 'https://www.paysera.com/payment-methods/',
            WebToPay_Routes::ROUTE_SMS_ANSWER => 'https://bank.paysera.com/psms/respond/',
            WebToPay_Routes::ROUTE_CALLBACK_SIGNING_KEYS => 'https://www.paysera.com/download/callback-signing-keys.json',
        ],
        self::SANDBOX => [
            WebToPay_Routes::ROUTE_PUBLIC_KEY => 'https://sandbox.paysera.com/download/public.key',
            WebToPay_Routes::ROUTE_PAYMENT => 'https://sandbox.paysera.com/pay/',
            WebToPay_Routes::ROUTE_PAYMENT_METHOD_LIST => 'https://sandbox.paysera.com/payment-methods/',
            WebToPay_Routes::ROUTE_SMS_ANSWER => 'https://sandbox.paysera.com/psms/respond/',
            WebToPay_Routes::ROUTE_CALLBACK_SIGNING_KEYS => 'https://sandbox.paysera.com/download/callback-signing-keys.json',
        ],
    ];

    private WebToPay_EnvReader $envReader;

    protected string $environment = self::PRODUCTION;

    protected array $customParams = [];

    protected ?int $projectId = null;

    protected ?string $password = null;

    protected bool $signedOnly = true;

    protected ?string $keyCacheDirectory = null;

    /**
     * Server URL where all requests should go.
     */
    protected string $payUrl;

    /**
     * Server URL where all non-lithuanian language requests should go.
     */
    protected string $payseraPayUrl;

    /**
     * Server URL where we can get XML with payment method data.
     */
    protected string $xmlUrl;

    protected WebToPay_Routes $routes;

    public function __construct(
        WebToPay_EnvReader $envReader,
        string $environment = self::PRODUCTION,
        array  $customParams = []
    ) {
        $this->envReader = $envReader;
        $this->environment = $environment;
        $this->customParams = $customParams;

        $this->initConfig();
    }

    public function getProjectId(): ?int
    {
        return $this->projectId;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function isSignedOnly(): bool
    {
        return $this->signedOnly;
    }

    public function getKeyCacheDirectory(): ?string
    {
        return $this->keyCacheDirectory;
    }

    public function getPayUrl(): string
    {
        return $this->payUrl;
    }

    public function getPayseraPayUrl(): string
    {
        return $this->payseraPayUrl;
    }

    public function getXmlUrl(): string
    {
        return $this->xmlUrl;
    }

    public function getRoutes(): WebToPay_Routes
    {
        return $this->routes;
    }

    public function switchEnvironment(string $environment): void
    {
        $this->environment = $environment;
        $this->initRoutes();
    }

    protected function initConfig(): void
    {
        foreach (self::PARAMS_TO_ENV_VARS_MAP as $targetProperty => $envName) {
            $this->initProperty($targetProperty, $envName);
        }

        $this->initSignedOnly();
        $this->initRoutes();
    }

    /**
     * @throws WebToPay_Exception_Configuration
     */
    private function initSignedOnly(): void
    {
        if (array_key_exists('signed_only', $this->customParams)) {
            throw new WebToPay_Exception_Configuration('WebToPay_Factory expects the "signedOnly" option, not "signed_only"');
        }
        if (!array_key_exists(self::PARAM_SIGNED_ONLY, $this->customParams)) {
            return;
        }
        if (!is_bool($this->customParams[self::PARAM_SIGNED_ONLY])) {
            throw new WebToPay_Exception_Configuration('The "signedOnly" option must be true or false');
        }

        $this->signedOnly = $this->customParams[self::PARAM_SIGNED_ONLY];
    }

    protected function initRoutes(): void
    {
        $this->routes = new WebToPay_Routes(
            $this->envReader,
            $this->environment,
            static::DEFAULT_ROUTES[$this->environment] ?? [],
            $this->customParams[static::PARAM_ROUTES] ?? [],
        );
    }

    protected function initProperty(string $targetProperty, ?string $envName): void
    {
        if (!property_exists($this, $targetProperty)) {
            return;
        }

        if ($this->initCustomVar($targetProperty)) {
            return;
        }

        if ($envName === null) {
            return;
        }

        $this->initEnvVar($envName, $targetProperty);
    }

    protected function initCustomVar($targetProperty): bool
    {
        if (!empty($this->customParams[$targetProperty])) {
            $this->{$targetProperty} = $this->customParams[$targetProperty];

            return true;
        }

        return false;
    }

    protected function initEnvVar(string $varName, string $targetProperty): void
    {
        $this->{$targetProperty} = $this->envReader->getAsString($varName, static::DEFAULT_VALUES[$targetProperty]);
    }
}
