<?php

declare(strict_types=1);

use Mockery\MockInterface;

if (!class_exists(AbstractTestCase::class)) {
    include(dirname(__FILE__) . '/AbstractTestCase.php');
}

class StaticMethods_WebToPayCase extends AbstractTestCase
{
    /**
     * @var WebToPay_Factory|MockInterface
     */
    protected $factoryMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factoryMock = Mockery::mock('overload:' . WebToPay_Factory::class);
    }

    /**
     * @throws WebToPayException
     */
    public function testBuildRequest(): void
    {
        $requestBuilderMock = $this->createMock(WebToPay_RequestBuilder::class);
        $requestBuilderMock->expects($this->once())
            ->method('buildRequest')
            ->with([]);

        $this->factoryMock->shouldReceive('getRequestBuilder')
            ->once()
            ->andReturn($requestBuilderMock);

        WebToPay::buildRequest([
            'projectid' => '123',
            'sign_password' => 'asdfghjkl',
        ]);
    }

    public function getDataForTestingRedirectToPayment(): iterable
    {
        yield 'headers are sent' => [
            'headers sent' => true,
            'output' => '<script type="text/javascript">window.location = "https://example.com";</script>'
                . 'Redirecting to <a href="https://example.com">https://example.com</a>. Please wait.',
            'expectedHeader' => null,
        ];

        yield 'headers are not sent' => [
            'headers sent' => false,
            'output' => 'Redirecting to <a href="https://example.com">https://example.com</a>. Please wait.',
            'expectedHeader' => 'Location: https://example.com',
        ];
    }

    /**
     * @dataProvider getDataForTestingRedirectToPayment
     * @throws WebToPayException
     */
    public function testRedirectToPayment(bool $headersSent, string $expectedOutput, ?string $expectedHeaders): void
    {
        $url = 'https://example.com';
        $requestBuilderMock = $this->createMock(WebToPay_RequestBuilder::class);
        $requestBuilderMock->expects($this->once())
            ->method('buildRequestUrlFromData')
            ->with([])
            ->willReturn($url);

        $this->factoryMock->shouldReceive('getRequestBuilder')
            ->once()
            ->andReturn($requestBuilderMock);

        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('headers_sent')
            ->withNoArgs()
            ->andReturn($headersSent);

        WebToPay::redirectToPayment([
            'projectid' => '123',
            'sign_password' => 'asdfghjkl',
        ]);

        $this->expectOutputString($expectedOutput);

        if (!$headersSent) {
            $sentHeaders = xdebug_get_headers();
            $this->assertContains($expectedHeaders, $sentHeaders);
        }
    }

    /**
     * @throws WebToPayException
     */
    public function testBuildRepeatRequest(): void
    {
        $orderId = 111111;

        $requestBuilderMock = $this->createMock(WebToPay_RequestBuilder::class);
        $requestBuilderMock->expects($this->once())
            ->method('buildRepeatRequest')
            ->with($orderId);

        $this->factoryMock->shouldReceive('getRequestBuilder')
            ->once()
            ->andReturn($requestBuilderMock);

        WebToPay::buildRepeatRequest([
            'projectid' => '123',
            'sign_password' => 'asdfghjkl',
            'orderid' => $orderId,
        ]);
    }

    /**
     * @throws WebToPayException
     * @throws WebToPay_Exception_Callback
     * @throws WebToPay_Exception_Configuration
     */
    public function testValidateAndParseData(): void
    {
        $request = [
            'data' => 'encodedData',
            'ss4' => 'c2ln',
            'ss4_kid' => 'active',
        ];

        $callbackValidatorMock = $this->createMock(WebToPay_CallbackValidator::class);
        $callbackValidatorMock->expects($this->once())
            ->method('validateAndParseData')
            ->with($request);

        $this->factoryMock->shouldReceive('getCallbackValidator')
            ->once()
            ->andReturn($callbackValidatorMock);

        WebToPay::validateAndParseData($request, 123, 'password');
    }

    /**
     * @dataProvider signedOnlyDataProvider
     *
     * @param array<int, bool> $signedOnlyArgument
     */
    public function testValidateAndParseDataPassesSignedOnlyToTheFactory(array $signedOnlyArgument, bool $expected): void
    {
        $this->factoryMock->shouldReceive('__construct')
            ->once()
            ->with(['projectId' => 123, 'password' => 'password', 'signedOnly' => $expected]);
        $this->factoryMock->shouldReceive('getCallbackValidator')
            ->andReturn($this->createMock(WebToPay_CallbackValidator::class));

        $this->assertSame(
            [],
            WebToPay::validateAndParseData(['data' => 'encodedData', 'ss4' => 'eA==', 'ss4_kid' => 'k1'], 123, 'password', ...$signedOnlyArgument)
        );
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function signedOnlyDataProvider(): array
    {
        return [
            'default' => [[], true],
            'on' => [[true], true],
            'off' => [[false], false],
        ];
    }

    public function testSmsAnswerAcceptsADecimalStringId(): void
    {
        $sender = $this->createMock(WebToPay_SmsAnswerSender::class);
        $sender->expects($this->once())->method('sendAnswer')->with($this->identicalTo(123), 'text');
        $this->factoryMock->shouldReceive('getSmsAnswerSender')->once()->andReturn($sender);
        /** @phpstan-ignore-next-line */
        WebToPay::smsAnswer(['id' => '123', 'msg' => 'text', 'sign_password' => 'secret']);
    }

    public function testInvalidSmsIdsFailBeforeSending(): void
    {
        $this->factoryMock->shouldNotReceive('getSmsAnswerSender');
        foreach (['', '12x', '1e3', (string) PHP_INT_MAX . '0', ['id']] as $id) {
            try {
                /** @phpstan-ignore-next-line */
                WebToPay::smsAnswer(['id' => $id, 'msg' => 'text', 'sign_password' => 'secret']);
                $this->fail('Invalid SMS ID was accepted');
            } catch (WebToPay_Exception_Validation $exception) {
                $this->assertSame(WebToPayException::E_INVALID, $exception->getCode());
            }
        }
    }

    public function testSmsFailureLogsTheReasonWithoutTheResponseOrMessage(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'webtopay');
        $sender = $this->createMock(WebToPay_SmsAnswerSender::class);
        $sender->method('sendAnswer')->willThrowException(
            new WebToPayException('Error: private response', WebToPayException::E_SMS_ANSWER)
        );
        $this->factoryMock->shouldReceive('getSmsAnswerSender')->once()->andReturn($sender);
        try {
            /** @phpstan-ignore-next-line */
            WebToPay::smsAnswer(['id' => 42, 'msg' => 'private text', 'sign_password' => 'private key', 'log' => $log]);
            $this->fail('Expected an SMS failure');
        } catch (WebToPayException $e) {
            $entry = file_get_contents($log);
            $this->assertStringContainsString('SMS ANSWER id=42', $entry);
            $this->assertStringContainsString('SMS service rejected the answer', $entry);
            $this->assertStringNotContainsString('private', $entry);
        } finally {
            unlink($log);
        }
    }

    public function testInvalidSignatureIsRefusedBeforeLoadingKeys(): void
    {
        $this->factoryMock->shouldNotReceive('getCallbackValidator');
        $this->expectException(WebToPay_Exception_Callback::class);
        WebToPay::validateAndParseData(['data' => 'data', 'ss4' => '!', 'ss4_kid' => 'key'], 123, 'secret');
    }

    public function getDataForTestingGetPaymentMethodList(): iterable
    {
        yield 'amount is null' => [
            'amount' => null,
            'currency' => 'EUR',
        ];

        yield 'currency is null' => [
            'amount' => 1000,
            'currency' => null,
        ];
    }

    /**
     * @dataProvider getDataForTestingGetPaymentMethodList
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Callback
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetPaymentMethodList(?int $amount, ?string $currency): void
    {
        $paymentMethodListProviderMock = $this->createMock(WebToPay_PaymentMethodListProvider::class);
        $paymentMethodListProviderMock->expects($this->once())
            ->method('getPaymentMethodList')
            ->with($amount, $currency);

        $this->factoryMock->shouldReceive('getPaymentMethodListProvider')
            ->once()
            ->andReturn($paymentMethodListProviderMock);

        WebToPay::getPaymentMethodList(123, $amount, $currency);
    }
}
