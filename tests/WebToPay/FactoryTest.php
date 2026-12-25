<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay_Factory
 */
class WebToPay_FactoryTest extends TestCase {

    /**
     * @var WebToPay_Factory
     */
    protected $factory;

    /**
     * @var WebToPay_Factory
     */
    protected $factoryWithoutConfiguration;

    /** @before */
    public function createFactories() {
        $this->factory = new WebToPay_Factory(array(
            'projectId' => '123',
            'password' => 'abc',
            'callbackSigningKeysFile' => __DIR__ . '/../fixtures/saved-key-list.json',
        ));
        $this->factoryWithoutConfiguration = new WebToPay_Factory();
    }

    /**
     * Tests getCallbackValidator
     */
    public function testGetCallbackValidator() {
        $validator = $this->factory->getCallbackValidator();
        $this->assertNotSame($validator, $this->factory->getCallbackValidator());
        $this->assertInstanceOf('WebToPay_CallbackValidator', $validator);
    }

    /**
     * Tests getRequestBuilder
     */
    public function testGetRequestBuilder() {
        $builder = $this->factory->getRequestBuilder();
        $this->assertSame($builder, $this->factory->getRequestBuilder());
        $this->assertNotSame($builder, $this->factory->useSandbox(true)->getRequestBuilder());
        $this->assertInstanceOf('WebToPay_RequestBuilder', $builder);
    }

    /**
     * Tests getSmsAnswerSender
     */
    public function testGetSmsAnswerSender() {
        $sender = $this->factory->getSmsAnswerSender();
        $this->assertSame($sender, $this->factory->getSmsAnswerSender());
        $this->assertNotSame($sender, $this->factory->useSandbox(true)->getSmsAnswerSender());
        $this->assertInstanceOf('WebToPay_SmsAnswerSender', $sender);
    }

    /**
     * Tests getPaymentMethodListProvider
     */
    public function testGetPaymentMethodListProvider() {
        $provider = $this->factory->getPaymentMethodListProvider();
        $this->assertSame($provider, $this->factory->getPaymentMethodListProvider());
        $this->assertNotSame($provider, $this->factory->useSandbox(true)->getPaymentMethodListProvider());
        $this->assertInstanceOf('WebToPay_PaymentMethodListProvider', $provider);
    }

    public static function missingConfigurationCases() {
        return array(
            array('getCallbackValidator', 'You have to provide project ID'),
            array('getRequestBuilder', 'You have to provide project password to sign request'),
            array('getSmsAnswerSender', 'You have to provide project password'),
            array('getPaymentMethodListProvider', 'You have to provide project ID'),
        );
    }

    /** @dataProvider missingConfigurationCases */
    public function testGetterWithoutConfiguration($method, $message) {
        try {
            $this->factoryWithoutConfiguration->$method();
            $this->fail($method . ' accepted missing configuration');
        } catch (WebToPay_Exception_Configuration $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
