<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class WebToPay_SignedOnlyTest extends TestCase
{
    private const PASSWORD = 'project-password';

    private const FORGED_SIGNATURE = ['ss1' => 'password', 'ss4' => 'eA==', 'ss4_kid' => 'k1'];

    private WebToPay_Util $util;

    private string $data;

    protected function setUp(): void
    {
        $this->util = new WebToPay_Util();
        $this->data = $this->util->encodeSafeUrlBase64('projectid=123&status=1');
    }

    public function testCallbackSignedByPayseraIsAccepted(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $signer = new WebToPay_Sign_SS4SignChecker(
            ['k1' => ['alg' => 'RS256', 'public_key' => openssl_pkey_get_details($key)['key']]],
            $this->util
        );
        openssl_sign($this->data, $signature, $key, OPENSSL_ALGO_SHA256);
        $request = ['data' => $this->data, 'ss4' => $this->util->encodeSafeUrlBase64($signature), 'ss4_kid' => 'k1'];

        $this->assertSame('1', $this->createValidator($signer)->validateAndParseData($request)['status']);

        $request['data'] = $this->util->encodeSafeUrlBase64('projectid=123&status=1&amount=1');
        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionMessage('Invalid sign parameters');
        $this->createValidator($signer)->validateAndParseData($request);
    }

    /**
     * @return iterable<string, array<int, array<string, mixed>>>
     */
    public function unsignedCallbacks(): iterable
    {
        yield 'data alone' => [[]];
        yield 'ss1 alone' => [['ss1' => 'password']];
        yield 'legacy signatures' => [['ss1' => 'password', 'ss2' => 'x', 'ss3' => 'x']];
        yield 'ss4 without a key ID' => [['ss1' => 'password', 'ss4' => 'x']];
        yield 'null placeholders' => [['ss1' => 'password', 'ss4' => null, 'ss4_kid' => null]];
        yield 'empty placeholders' => [['ss1' => 'password', 'ss4' => '', 'ss4_kid' => '']];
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

        $this->assertMissingSignature(function () use ($validator): void {
            $validator->validateAndParseData(['data' => $this->data]);
        });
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
        $this->assertSame(true, $default->isSignedOnly());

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
