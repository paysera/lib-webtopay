<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay
 */
class WebToPayTest extends TestCase {

    public function testMalformedRequestsAreRefusedBeforeLoadingKeys() {
        $missingSignature = 'Missing callback field: ss4. Read Callback signatures in the README '
            . 'before changing Used documentation version to 4.0.';
        foreach (array(
            array(array(), '"data" parameter not found'),
            array(array('data' => ''), '"data" parameter is empty'),
            array(array('data' => array('x')), '"data" parameter must be a string'),
            array(array('data' => 'x', 'ss2' => array('y')), '"ss2" parameter must be a string'),
            array(array('data' => 'x', 'ss2' => 'y'), $missingSignature),
            array(array('data' => 'x', 'ss4_kid' => 'k1', 'ss4' => null), $missingSignature),
            array(array('data' => 'x', 'ss4' => 'YQ=='), 'Missing callback field: ss4_kid'),
            array(array('data' => 'x', 'ss4' => '', 'ss4_kid' => 'k1'), $missingSignature),
            array(array('data' => 'x', 'ss4' => '!a', 'ss4_kid' => 'k1'), 'Invalid callback field: ss4'),
            array(array('data' => 'x', 'ss4' => 'YQ==', 'ss4_kid' => 'k 1'), 'Malformed callback signing key id'),
        ) as $case) {
            list($request, $message) = $case;
            try {
                WebToPay::validateAndParseData($request, null, 'secret');
                $this->fail('The malformed request was accepted');
            } catch (WebToPay_Exception_Callback $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testWellFormedRequestsReachFactoryProjectIdCheck() {
        foreach (array(
            array('data' => 'x', 'ss4' => 'YQ==', 'ss4_kid' => 'k1'),
            array('data' => 'x', 'ss4' => null, 'ss4_kid' => null),
            array('data' => 'x', 'ss4' => '', 'ss4_kid' => ''),
        ) as $request) {
            try {
                WebToPay::validateAndParseData($request, null, 'secret');
                $this->fail('Accepted a request without a project ID');
            } catch (WebToPay_Exception_Configuration $exception) {
                $this->assertSame('You have to provide project ID', $exception->getMessage());
            }
        }
    }

    public function testCheckResponseAcceptsOnlyConfirmedPaymentsAndSmsAndLogsEachResultOnce() {
        $dir = sys_get_temp_dir() . '/webtopay-check-' . bin2hex(openssl_random_pseudo_bytes(16));
        mkdir($dir, 0700);
        $source = dirname(__DIR__) . '/src';
        foreach (array('includes.php', 'WebToPay.php', 'WebToPayException.php') as $file) {
            copy($source . '/' . $file, $dir . '/' . $file);
        }
        symlink($source . '/WebToPay', $dir . '/WebToPay');
        $command = escapeshellarg(PHP_BINARY) . ' -d date.timezone=UTC '
            . escapeshellarg(__DIR__ . '/fixtures/check-response.php') . ' ' . escapeshellarg($dir);
        exec($command, $output, $exit);
        $entries = is_file($dir . '/events.log') ? file($dir . '/events.log', FILE_IGNORE_NEW_LINES) : array();
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);

        $this->assertSame(0, $exit, implode("\n", $output));
        $refused = (string) WebToPayException::E_DEPRECATED_USAGE;
        $this->assertSame(array('1', $refused, $refused, $refused, 'sms-123'), array_slice($output, -5));
        $missing = (string) WebToPayException::E_MISSING_SIGNATURE;
        $encrypted = PHP_VERSION_ID < 70100 ? array($missing, $missing) : array('1', '1', $missing, $missing);
        $this->assertSame($encrypted, array_slice($output, -5 - count($encrypted), count($encrypted)));
        $configuration = 'WebToPay_Exception_Configuration';
        $signedOnly = array('1', '1', 'WebToPay_Exception_Callback', $configuration, $configuration, 'OK', 'ERR', 'ERR', 'ERR');
        $this->assertSame($signedOnly, array_slice($output, -14 - count($encrypted), 9));
        $this->assertCount(5, $entries);
        foreach (array('OK', 'ERR', 'ERR', 'ERR', 'OK') as $index => $result) {
            $this->assertSame(0, strpos($entries[$index], $result . ' '));
            $prefix = 'v' . WebToPay::LIBRARY_VERSION . ' protocol=' . WebToPay::VERSION . ': CALLBACK';
            $this->assertNotFalse(strpos($entries[$index], $prefix));
            $this->assertFalse(strpos($entries[$index], 'private'));
        }
        $this->assertNotFalse(strpos($entries[0], 'orderid=7 requestid=8 status=1'));
        $this->assertNotFalse(strpos($entries[1], 'orderid=7 requestid=8 status=5'));
        $this->assertNotFalse(strpos($entries[2], 'orderid=7 requestid=8 status=0'));
        $this->assertNotFalse(strpos($entries[3], 'orderid=7 requestid=8'));
        $this->assertNotFalse(strpos($entries[4], 'id=sms-123'));
    }

    public function testCheckResponseLogsOnlyTheCallbackError() {
        $log = tempnam(sys_get_temp_dir(), 'webtopay-log');
        $query = array('data' => 'private-data', 'ss2' => array('private-signature'), 'orderid' => 'private-forged');
        $options = array('sign_password' => 'private-password', 'log' => $log);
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

    public function testPrivateLogIdentifiersAreLimitedToTheCallbackTypeAndOneLine() {
        $format = new ReflectionMethod('WebToPay', 'formatLogIdentifiers');
        $format->setAccessible(true);
        $data = array(
            'orderid' => "a\r\nb c",
            'requestid' => '12',
            'status' => '5',
            'id' => "4\n2",
            'msg' => 'private-text',
            'sign_password' => 'private-password',
            'ss4' => 'private-signature',
        );
        $this->assertSame(' orderid=ab%20c requestid=12 status=5', $format->invoke(null, $data, 'macro'));
        $this->assertSame(' id=42', $format->invoke(null, $data, 'micro'));
        $this->assertSame('', $format->invoke(null, array('orderid' => array('private')), 'macro'));
    }

    public function testPrivateLogIncludesLocalTechnicalReasonsAndOmitsSmsResponse() {
        $format = new ReflectionMethod('WebToPay', 'formatLogError');
        $format->setAccessible(true);
        $reason = new Exception("set\ncaFile");
        $service = new WebToPayException('Connection failed', WebToPayException::E_SERVICE, $reason);
        $file = new WebToPay_Exception_Configuration('Invalid saved list', 0, $reason);
        $sms = new WebToPayException('private-response', WebToPayException::E_SMS_ANSWER, $reason);
        $this->assertSame('WebToPayException (10): Connection failed (set caFile)', $format->invoke(null, $service));
        $this->assertSame('WebToPay_Exception_Configuration (0): Invalid saved list (set caFile)', $format->invoke(null, $file));
        $this->assertSame('WebToPayException (7): SMS answer failed', $format->invoke(null, $sms));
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

