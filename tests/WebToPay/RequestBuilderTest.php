<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay_RequestBuilder
 */
class WebToPay_RequestBuilderTest extends TestCase {
    /**
     * @var WebToPay_UrlBuilder
     */
    protected $urlBuilder;

    /**
     * @var WebToPay_Util
     */
    protected $util;

    /**
     * @var WebToPay_RequestBuilder
     */
    protected $builder;

    /** @before */
    public function createRequestBuilder() {
        $this->util = $this->getMockBuilder('WebToPay_Util')->getMock();
        $this->urlBuilder = $this->getMockBuilder('WebToPay_UrlBuilder')
            ->disableOriginalConstructor()
            ->getMock();

        $this->builder = new WebToPay_RequestBuilder(123, 'secret', $this->util, $this->urlBuilder);
    }

    public function testBuildRequestWithNoOrderId() {
        $this->assertInvalidRequest(array(), 'orderid', WebToPayException::E_MISSING);
    }

    public function testBuildRequestWithInvalidCurrency() {
        $this->assertInvalidRequest(array('orderid' => 123, 'currency' => 'litai'), 'currency', WebToPayException::E_MAXLEN);
    }

    private function assertInvalidRequest(array $data, $field, $code) {
        try {
            $this->builder->buildRequest($data + array(
                'accepturl' => 'http://local.test/',
                'cancelurl' => 'http://local.test/',
                'callbackurl' => 'http://local.test/',
            ));
            $this->fail('The request builder accepted an invalid ' . $field);
        } catch (WebToPay_Exception_Validation $exception) {
            $this->assertSame($field, $exception->getField());
            $this->assertSame($code, $exception->getCode());
        }
    }

    /**
     * Tests buildRequest method
     */
    public function testBuildRequest() {
        $this->util
            ->expects($this->once())
            ->method('encodeSafeUrlBase64')
            ->with(
                'orderid=123&accepturl=http%3A%2F%2Flocal.test%2F&cancelurl=http%3A%2F%2Flocal.test%2F'
                    . '&callbackurl=http%3A%2F%2Flocal.test%2F&amount=100&some-other-parameter=abc'
                    . '&version=4.0.0&projectid=123'
            )
            ->will($this->returnValue('encoded'));
        $this->assertEquals(
            array('data' => 'encoded', 'sign' => md5('encodedsecret')),
            $this->builder->buildRequest(array(
                'orderid' => 123,
                'accepturl' => 'http://local.test/',
                'cancelurl' => 'http://local.test/',
                'callbackurl' => 'http://local.test/',
                'amount' => 100,
                'some-other-parameter' => 'abc',
            ))
        );
    }

    /**
     * Tests buildRepeatRequest method
     */
    public function testBuildRepeatRequest() {
        $this->util
            ->expects($this->once())
            ->method('encodeSafeUrlBase64')
            ->with('orderid=123&version=4.0.0&projectid=123&repeat_request=1')
            ->will($this->returnValue('encoded'));
        $this->assertEquals(
            array('data' => 'encoded', 'sign' => md5('encodedsecret')),
            $this->builder->buildRepeatRequest(123)
        );
    }
}
