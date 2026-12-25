<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay
 */
class WebToPayTest extends TestCase {

    public function testMalformedRequestsAreRefusedBeforeLoadingKeys() {
        foreach (array(
            array(),
            array('data' => ''),
            array('data' => array('x')),
            array('data' => 'x', 'ss2' => array('y')),
        ) as $request) {
            try {
                WebToPay::validateAndParseData($request, 123, 'secret');
                $this->fail('The malformed request was accepted');
            } catch (WebToPay_Exception_Callback $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testCheckResponseLogsOnlyTheCallbackError() {
        $log = tempnam(sys_get_temp_dir(), 'webtopay-log');
        $query = array('data' => 'private-data', 'ss2' => array('private-signature'));
        $options = array('projectid' => 123, 'sign_password' => 'private-password', 'log' => $log);
        try {
            WebToPay::checkResponse($query, $options);
        } catch (WebToPay_Exception_Callback $exception) {
            $entry = file_get_contents($log);
            unlink($log);
            $this->assertSame(1, substr_count($entry, "\n"));
            $this->assertNotFalse(strpos($entry, 'WebToPay_Exception_Callback'));
            $this->assertNotFalse(strpos($entry, $exception->getMessage()));
            $this->assertFalse(strpos($entry, 'private-'));
            return;
        }
        unlink($log);
        $this->fail('The malformed request was accepted');
    }

    public function testGetPaymentUrl() {
        $url = WebToPay::getPaymentUrl('LIT');
        $this->assertEquals($url, WebToPay::PAY_URL);
        $url = WebToPay::getPaymentUrl('ENG');
        $this->assertEquals($url, 'https://bank.paysera.com/pay/');
    }

    /**
     * Exception should be thrown if project id is not given
     */
    public function testBuildRequestWithoutProjectId() {
        try {
            WebToPay::buildRequest(array(
                'orderid' => '123',
                'accepturl' => 'http://local.test/accept',
                'cancelurl' => 'http://local.test/cancel',
                'callbackurl' => 'http://local.test/callback',
                'sign_password' => 'asdfghjkl',
            ));
            $this->fail('Accepted a request without a project ID');
        } catch (WebToPayException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    /**
     * Exception should be thrown if order id is not given
     */
    public function testBuildRepeatRequestWithoutProjectId() {
        try {
            WebToPay::buildRepeatRequest(array(
                'sign_password' => 'asdfghjkl',
                'projectid' => '123',
            ));
            $this->fail('Accepted a repeat request without an order ID');
        } catch (WebToPayException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }
}

