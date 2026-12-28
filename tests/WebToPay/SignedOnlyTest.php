<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class WebToPay_SignedOnlyTest extends TestCase
{
    private const PASSWORD = 'project-password';

    private const FORGED_SIGNATURE = ['ss1' => 'password', 'ss2' => 'x', 'ss3' => 'x'];

    private WebToPay_Util $util;

    private string $data;

    protected function setUp(): void
    {
        $this->util = new WebToPay_Util();
        $this->data = $this->util->encodeSafeUrlBase64('projectid=123&status=1');
    }

    public function testCallbacksSignedByPayseraAreAccepted(): void
    {
        [$privateKey, $signer] = $this->createKeyAndSigner();
        $signatures = [
            'ss2' => $this->sign($privateKey, OPENSSL_ALGO_SHA1),
            'ss3' => $this->sign($privateKey, OPENSSL_ALGO_SHA256),
        ];

        foreach ([['ss2'], ['ss3'], ['ss2', 'ss3']] as $fields) {
            $request = ['data' => $this->data] + array_intersect_key($signatures, array_flip($fields));
            $this->assertSame('1', $this->createValidator($signer)->validateAndParseData($request)['status']);
        }
        foreach ([null, ''] as $absent) {
            $request = ['data' => $this->data, 'ss2' => $signatures['ss2'], 'ss3' => $absent];
            $this->assertSame('1', $this->createValidator($signer)->validateAndParseData($request)['status']);
        }
    }

    public function testSwitchingTheEnvironmentLoadsItsOwnKey(): void
    {
        $client = new class () extends WebToPay_WebClient {
            public array $uris = [];

            public string $publicKey = '';

            public function getKeyMaterial(string $uri): string
            {
                $this->uris[] = $uri;

                return $this->publicKey;
            }
        };
        $client->publicKey = openssl_pkey_get_details($this->createKeyAndSigner()[0])['key'];
        $factory = new class (['projectId' => 123, 'password' => self::PASSWORD]) extends WebToPay_Factory {
            public ?WebToPay_WebClient $client = null;

            protected function getWebClient(): WebToPay_WebClient
            {
                return $this->client;
            }
        };
        $factory->client = $client;

        foreach ([true, true, false] as $useSandbox) {
            $factory->useSandbox($useSandbox)->getCallbackValidator();
        }

        $this->assertSame(
            ['https://sandbox.paysera.com/download/public.key', 'https://www.paysera.com/download/public.key'],
            $client->uris
        );
    }

    public function testSourceFilesLoadWithoutComposer(): void
    {
        $code = 'require $argv[1]; new WebToPay_Factory(["signedOnly" => true]);'
            . ' try { WebToPay::validateAndParseData(["data" => "x"], 1, "x", true); }'
            . ' catch (WebToPay_Exception_Callback $exception) { echo $exception->getCode(); }';
        $output = shell_exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'display_errors=1', '-r', $code, '--', dirname(__DIR__, 2) . '/src/includes.php',
        ])));

        $this->assertSame((string) WebToPayException::E_MISSING_SIGNATURE, $output);
    }

    public function testInvalidPayseraSignatureIsRefused(): void
    {
        [$privateKey] = $this->createKeyAndSigner();
        [, $signer] = $this->createKeyAndSigner();
        $signature = $this->sign($privateKey, OPENSSL_ALGO_SHA256);

        $this->expectException(WebToPay_Exception_Callback::class);
        $this->createValidator($signer)->validateAndParseData(
            $this->withPasswordSignature(['ss1' => 'password', 'ss3' => $signature])
        );
    }

    /**
     * @return array{0: resource|OpenSSLAsymmetricKey, 1: WebToPay_Sign_SSOpenSslSignChecker}
     */
    private function createKeyAndSigner(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        return [$key, new WebToPay_Sign_SSOpenSslSignChecker(openssl_pkey_get_details($key)['key'], $this->util)];
    }

    /**
     * @param resource|OpenSSLAsymmetricKey $privateKey
     */
    private function sign($privateKey, int $algorithm): string
    {
        openssl_sign($this->data, $signature, $privateKey, $algorithm);

        return $this->util->encodeSafeUrlBase64($signature);
    }

    /**
     * @return iterable<string, array<int, array<string, mixed>>>
     */
    public function unsignedCallbacks(): iterable
    {
        yield 'data alone' => [[]];
        yield 'ss1 alone' => [['ss1' => 'password']];
        yield 'null placeholders' => [['ss1' => 'password', 'ss2' => null, 'ss3' => null]];
        yield 'empty placeholders' => [['ss1' => 'password', 'ss2' => '', 'ss3' => '']];
        yield 'array values' => [['ss1' => 'password', 'ss2' => ['x'], 'ss3' => ['x']]];
    }

    /**
     * @dataProvider unsignedCallbacks
     *
     * @param array<string, mixed> $signature
     */
    public function testValidatorRefusesUnsignedCallbacksWithoutCallingTheSigner(array $signature): void
    {
        $signer = $this->createMock(WebToPay_Sign_SignCheckerInterface::class);
        $signer->expects($this->never())->method('checkSign');

        $this->assertMissingSignature(function () use ($signer, $signature): void {
            $this->createValidator($signer)->validateAndParseData($this->withPasswordSignature($signature));
        });
    }

    public function testStaticMethodRefusesUnsignedCallbacksBeforeCreatingTheFactory(): void
    {
        $this->assertMissingSignature(function (): void {
            WebToPay::validateAndParseData(['data' => $this->data], null, self::PASSWORD, true);
        });
    }

    public function testPasswordSignerIsRefused(): void
    {
        $this->expectException(WebToPay_Exception_Configuration::class);
        $this->expectExceptionMessage('The ss1 sign checker relies on the project password');
        $this->createValidator(new WebToPay_Sign_SS1SignChecker(self::PASSWORD))
            ->validateAndParseData($this->withPasswordSignature(self::FORGED_SIGNATURE));
    }

    public function testPasswordSignerFromAFactorySubclassIsRefused(): void
    {
        $factory = new class (['projectId' => 123, 'password' => self::PASSWORD, 'signedOnly' => true]) extends WebToPay_Factory {
            protected function getSigner(): WebToPay_Sign_SignCheckerInterface
            {
                return new WebToPay_Sign_SS1SignChecker('project-password');
            }
        };

        $this->expectException(WebToPay_Exception_Configuration::class);
        $factory->getCallbackValidator()->validateAndParseData($this->withPasswordSignature(self::FORGED_SIGNATURE));
    }

    public function testWrappedPasswordSignerNeverReceivesThePasswordSignature(): void
    {
        $signer = new class () implements WebToPay_Sign_SignCheckerInterface {
            public function checkSign(array $request): bool
            {
                return (new WebToPay_Sign_SS1SignChecker('project-password'))->checkSign($request);
            }
        };

        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionMessage('Not enough parameters in callback');
        $this->createValidator($signer)->validateAndParseData($this->withPasswordSignature(self::FORGED_SIGNATURE));
    }

    public function testValidatorSubclassWithoutTheParentConstructorKeepsTheDefault(): void
    {
        $validator = new class ($this->createMock(WebToPay_Sign_SignCheckerInterface::class)) extends WebToPay_CallbackValidator {
            public function __construct(WebToPay_Sign_SignCheckerInterface $signer)
            {
                $this->signer = $signer;
                $this->util = new WebToPay_Util();
                $this->projectId = 123;
                $this->password = 'project-password';
            }
        };

        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionMessage('Callback data decryption failed');
        $validator->validateAndParseData(['data' => $this->util->encodeSafeUrlBase64(str_repeat('x', 40))]);
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public function invalidOptions(): iterable
    {
        yield 'text false' => ['false'];
        yield 'text off' => ['off'];
        yield 'empty text' => [''];
        yield 'integer' => [1];
        yield 'null' => [null];
    }

    /**
     * @dataProvider invalidOptions
     *
     * @param mixed $option
     */
    public function testFactoryRefusesAnOptionThatIsNotABoolean($option): void
    {
        $this->expectException(WebToPay_Exception_Configuration::class);
        $this->expectExceptionMessage('The "signedOnly" option must be true or false');
        new WebToPay_Factory([WebToPay_Config::PARAM_SIGNED_ONLY => $option]);
    }

    public function testFactoryRefusesTheOptionNameOfCheckResponse(): void
    {
        $this->expectException(WebToPay_Exception_Configuration::class);
        new WebToPay_Factory(['signed_only' => true]);
    }

    public function testOptionSurvivesSwitchingEnvironments(): void
    {
        $default = new WebToPay_Config(new WebToPay_EnvReader());
        $this->assertSame(false, $default->isSignedOnly());

        foreach ([true, false] as $option) {
            $config = new WebToPay_Config(new WebToPay_EnvReader(), WebToPay_Config::PRODUCTION, ['signedOnly' => $option]);
            $config->switchEnvironment(WebToPay_Config::SANDBOX);
            $this->assertSame($option, $config->isSignedOnly());
        }
    }

    /**
     * @param array<string, mixed> $signature
     *
     * @return array<string, mixed>
     */
    private function withPasswordSignature(array $signature): array
    {
        if (isset($signature['ss1'])) {
            $signature['ss1'] = md5($this->data . self::PASSWORD);
        }

        return ['data' => $this->data] + $signature;
    }

    private function createValidator(WebToPay_Sign_SignCheckerInterface $signer): WebToPay_CallbackValidator
    {
        return new WebToPay_CallbackValidator(123, $signer, $this->util, self::PASSWORD, true);
    }

    private function assertMissingSignature(callable $action): void
    {
        try {
            $action();
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertSame(WebToPayException::E_MISSING_SIGNATURE, $exception->getCode());
            $this->assertStringContainsString('Only callbacks signed by Paysera are accepted', $exception->getMessage());

            return;
        }
        $this->fail('An unsigned callback was accepted');
    }
}
