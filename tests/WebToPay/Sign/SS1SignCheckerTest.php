<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay_Sign_SS1SignChecker
 */
class WebToPay_Sign_SS1SignCheckerTest extends TestCase {

    /**
     * @var WebToPay_Sign_SS1SignChecker
     */
    protected $signChecker;

    /** @before */
    public function createSignChecker() {
        $this->signChecker = new WebToPay_Sign_SS1SignChecker('secret');
    }

    public function testCheckSignWithoutInformation() {
        try {
            $this->signChecker->checkSign(array(
                'projectid' => '123',
                'ss1' => 'asd',
                'ss2' => 'zxc',
            ));
            $this->fail('The signature checker accepted a request without data');
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertSame('Not enough parameters in callback. Possible version mismatch', $exception->getMessage());
        }
    }

    /**
     * Tests checkSign
     */
    public function testCheckSign() {
        $this->assertTrue($this->signChecker->checkSign(array(
            'data' => 'encodedData',
            'ss1' => md5('encodedDatasecret'),
            'ss2' => 'bad-ss2',
        )));
        $this->assertFalse($this->signChecker->checkSign(array(
            'data' => 'encodedData',
            'ss1' => md5('encodedDatasecret1'),
            'ss2' => 'bad-ss2',
        )));
    }
}
