<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class Functional_PaymentMethodListProviderTest extends TestCase
{
    protected WebToPay_PaymentMethodListProvider $paymentMethodListProvider;

    /**
     * @dataProvider getPaymentMethodListDataProvider
     *
     * @throws WebToPayException
     */
    public function testGetPaymentMethodList(string $dataUrl, ?float $amount): void
    {
        $projectId = 123;
        $currency = 'EUR';
        $xmlAsString = file_get_contents(__DIR__ . '/data/payment-methods.xml');

        $webClient = $this->createMock(WebToPay_WebClient::class);
        $webClient->expects($this->once())
            ->method('get')
            ->with($dataUrl)
            ->willReturn($xmlAsString);

        $urlBuilder = $this->createMock(WebToPay_UrlBuilder::class);
        $urlBuilder->expects($this->once())
            ->method('buildForPaymentsMethodList')
            ->with($projectId, (string) $amount, $currency)
            ->willReturn($dataUrl);

        $paymentMethodListProvider = new WebToPay_PaymentMethodListProvider($projectId, $webClient, $urlBuilder);
        $paymentMethodList = $paymentMethodListProvider->getPaymentMethodList($amount, $currency);

        $this->assertEquals($projectId, $paymentMethodList->getProjectId());
        $this->assertEquals($currency, $paymentMethodList->getCurrency());

        $filterForAmount = $paymentMethodList->filterForAmount(10000, 'EUR');
        $filteredPaymentMethods = $filterForAmount
            ->getCountry('lt')
            ->getGroup('e-banking')
            ->getPaymentMethods();

        $this->assertCount(1, $filteredPaymentMethods);
        $this->assertArrayHasKey('wallet', $filteredPaymentMethods);
        $this->assertArrayNotHasKey('no_trustly', $filteredPaymentMethods);

        $this->assertInstanceOf(WebToPay_PaymentMethodList::class, $paymentMethodList);

        $this->assertCount(1, $paymentMethodList->getCountries());
        $this->assertArrayHasKey('lt', $paymentMethodList->getCountries());
        $this->assertEquals('lt', $paymentMethodList->getDefaultLanguage());

        $paymentsForCountry = $paymentMethodList->getCountry('lt');
        $this->assertInstanceOf(WebToPay_PaymentMethodCountry::class, $paymentsForCountry);
        $this->assertEquals('lt', $paymentsForCountry->getDefaultLanguage());
        $this->assertFalse($paymentsForCountry->isEmpty());
        $this->assertEquals('Norway', $paymentsForCountry->getTitle('en'));
        $this->assertSame(
            $paymentsForCountry->getTitle($paymentsForCountry->getDefaultLanguage()),
            $paymentsForCountry->getTitle('non-existent language key')
        );

        $filterForAmount = $paymentsForCountry->filterForAmount(10, 'EUR');
        $this->assertCount(2, $filterForAmount->getGroups());
        $this->assertArrayHasKey('e-banking', $filterForAmount->getGroups());
        $this->assertArrayHasKey('other', $filterForAmount->getGroups());

        $filterForAmount = $paymentsForCountry->filterForAmount(10000, 'EUR');
        $this->assertCount(2, $filterForAmount->getGroups());
        $this->assertArrayHasKey('e-banking', $filterForAmount->getGroups());
        $this->assertArrayHasKey('other', $filterForAmount->getGroups());

        $filterForIban = $paymentsForCountry->filterForIban(true);
        $this->assertCount(1, $filterForIban->getGroups());
        $this->assertArrayHasKey('other', $filterForIban->getGroups());
        $this->assertCount(1, $filterForIban->getPaymentMethods());
        $this->assertArrayHasKey('vb2', $filterForIban->getPaymentMethods());

        $groups = $paymentsForCountry->getGroups();
        $this->assertCount(2, $groups);
        $this->assertArrayHasKey('e-banking', $groups);
        $this->assertArrayHasKey('other', $groups);

        $paymentMethodGroup = $groups['e-banking'];
        $this->assertEquals($paymentMethodGroup, $paymentsForCountry->getGroup('e-banking'));
        $paymentMethods = $paymentMethodGroup->getPaymentMethods();
        $this->assertCount(2, $paymentMethods);
        $this->assertArrayHasKey('wallet', $paymentMethods);
        $this->assertArrayHasKey('no_trustly', $paymentMethods);

        $paymentMethod = $paymentMethodGroup->getPaymentMethod('wallet');
        $this->assertNotNull($paymentMethod);
        $this->assertEquals('wallet', $paymentMethod->getKey());
    }

    public static function getPaymentMethodListDataProvider(): iterable
    {
        $dataUrl = 'https://sandbox.paysera.com/payment-methods/?projectid=123&currency=EU';

        return [
            [$dataUrl . '&amount=100', 100],
            [$dataUrl, null],
        ];
    }

    public function testOnlyTheLastPaymentMethodListIsCached(): void
    {
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->expects($this->exactly(3))->method('get')->willReturn(
            file_get_contents(__DIR__ . '/data/payment-methods.xml')
        );
        $factory = new WebToPay_Factory(['projectId' => 123]);
        $provider = new WebToPay_PaymentMethodListProvider(123, $client, $factory->getUrlBuilder());
        $first = $provider->getPaymentMethodList(100, 'EUR');
        $second = $provider->getPaymentMethodList(200, 'EUR');
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $provider->getPaymentMethodList(200, 'EUR'));
        $this->assertNotSame($first, $provider->getPaymentMethodList(100, 'EUR'));
    }

    public function testNullCurrencyUsesTheEuroUrlAndList(): void
    {
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->expects($this->once())->method('get')
            ->with($this->stringEndsWith('/currency:EUR/amount:100'))
            ->willReturn(file_get_contents(__DIR__ . '/data/payment-methods.xml'));
        $factory = new WebToPay_Factory(['projectId' => 123]);
        $provider = new WebToPay_PaymentMethodListProvider(123, $client, $factory->getUrlBuilder());
        $list = $provider->getPaymentMethodList(100, null);
        $this->assertSame('EUR', $list->getCurrency());
        $this->assertSame($list, $provider->getPaymentMethodList(100, 'EUR'));
    }

    public function testOnlyPopulatedPaymentDocumentsAreCached(): void
    {
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->expects($this->exactly(3))->method('get')->willReturnOnConsecutiveCalls(
            '<html><body>Maintenance</body></html>',
            '<payment_types_document currency="EUR"/>',
            file_get_contents(__DIR__ . '/data/payment-methods.xml')
        );
        $factory = new WebToPay_Factory(['projectId' => 123]);
        $provider = new WebToPay_PaymentMethodListProvider(123, $client, $factory->getUrlBuilder());
        try {
            $provider->getPaymentMethodList(100, 'EUR');
            $this->fail('Expected the maintenance page to be rejected');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
        $this->assertSame([], $provider->getPaymentMethodList(100, 'EUR')->getCountries());
        $this->assertArrayHasKey('lt', $provider->getPaymentMethodList(100, 'EUR')->getCountries());
    }

    public function testExceptionExpectationDueEmptyRootNode(): void
    {
        $webClient = $this->createMock(WebToPay_WebClient::class);
        $webClient->expects($this->once())
            ->method('get')
            ->willReturn('');

        $urlBuilder = $this->createMock(WebToPay_UrlBuilder::class);
        $urlBuilder->expects($this->once())
            ->method('buildForPaymentsMethodList');

        $paymentMethodListProvider = new WebToPay_PaymentMethodListProvider(123, $webClient, $urlBuilder);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionMessage('Unable to load XML from remote server');
        $this->expectExceptionCode(WebToPayException::E_SERVICE);
        $paymentMethodListProvider->getPaymentMethodList(0, 'EUR');
    }
}
