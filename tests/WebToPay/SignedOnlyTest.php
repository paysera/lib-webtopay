<?php

use PHPUnit\Framework\TestCase;

class WebToPay_SignedOnlyTest_PasswordSignerFactory extends WebToPay_Factory {

    protected function getSigner() {
        return new WebToPay_Sign_SS1SignChecker('project-password');
    }
}

class WebToPay_SignedOnlyTest_OldValidatorFactory extends WebToPay_SignedOnlyTest_PasswordSignerFactory {

    public function getCallbackValidator() {
        return new WebToPay_CallbackValidator(123, $this->getSigner(), $this->getUtil(), 'project-password');
    }
}

class WebToPay_SignedOnlyTest_WrappedSigner implements WebToPay_Sign_SignCheckerInterface {

    public function checkSign(array $request) {
        $signer = new WebToPay_Sign_SS1SignChecker('project-password');

        return $signer->checkSign($request);
    }
}

class WebToPay_SignedOnlyTest_Settings implements ArrayAccess {

    private $values;

    public function __construct(array $values) {
        $this->values = $values;
    }

    #[\ReturnTypeWillChange]
    public function offsetExists($offset) {
        return isset($this->values[$offset]);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset) {
        return $this->values[$offset];
    }

    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value) {
        $this->values[$offset] = $value;
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset($offset) {
        unset($this->values[$offset]);
    }
}

class WebToPay_SignedOnlyTest extends TestCase {

    const PASSWORD = 'project-password';

    private function getUnsignedCallbacks() {
        $data = $this->createData();
        $passwordSignature = md5($data . self::PASSWORD);

        return array(
            array('data' => $data),
            array('data' => $data, 'ss1' => $passwordSignature),
            array('data' => $data, 'ss1' => $passwordSignature, 'ss2' => 'x', 'ss3' => 'x'),
            array('data' => $data, 'ss1' => $passwordSignature, 'ss4' => 'eA=='),
            array('data' => $data, 'ss1' => $passwordSignature, 'ss4' => null, 'ss4_kid' => null),
            array('data' => $data, 'ss1' => $passwordSignature, 'ss4' => '', 'ss4_kid' => ''),
        );
    }

    private function createData() {
        $util = new WebToPay_Util();

        return $util->encodeSafeUrlBase64('projectid=123&status=1');
    }

    private function createForgedCallback() {
        $data = $this->createData();

        return array('data' => $data, 'ss1' => md5($data . self::PASSWORD), 'ss4' => 'eA==', 'ss4_kid' => 'k1');
    }

    private function createValidator(WebToPay_Sign_SignCheckerInterface $signer, $password = self::PASSWORD, $signedOnly = true) {
        return new WebToPay_CallbackValidator(123, $signer, new WebToPay_Util(), $password, $signedOnly);
    }

    private function getError(Closure $action) {
        try {
            $action();
        } catch (WebToPayException $exception) {
            return $exception;
        }
        $this->fail('The callback was accepted');
    }

    public function testValidatorRefusesUnsignedCallbacksWithoutCallingTheSigner() {
        $signer = $this->getMockBuilder('WebToPay_Sign_SignCheckerInterface')->getMock();
        $signer->expects($this->never())->method('checkSign');
        foreach (array(self::PASSWORD, '') as $password) {
            $validator = $this->createValidator($signer, $password);
            foreach ($this->getUnsignedCallbacks() as $request) {
                $error = $this->getError(function () use ($validator, $request) {
                    $validator->validateAndParseData($request);
                });
                $this->assertSame(WebToPayException::E_MISSING_SIGNATURE, $error->getCode());
            }
        }
    }

    public function testCallbackSignedByPayseraIsAccepted() {
        $util = new WebToPay_Util();
        $key = openssl_pkey_new(array('private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
        $details = openssl_pkey_get_details($key);
        $signer = new WebToPay_Sign_SS4SignChecker(
            array('k1' => array('alg' => 'RS256', 'public_key' => $details['key'])),
            $util
        );
        $request = $this->createForgedCallback();
        openssl_sign($request['data'], $signature, $key, OPENSSL_ALGO_SHA256);
        $signed = array('ss4' => $util->encodeSafeUrlBase64($signature)) + $request;
        $validator = $this->createValidator($signer);

        $result = $validator->validateAndParseData($signed);
        $this->assertSame('1', $result['status']);
        $error = $this->getError(function () use ($validator, $request) {
            $validator->validateAndParseData($request);
        });
        $this->assertInstanceOf('WebToPay_Exception_Callback', $error);
    }

    public function testPasswordSignersAreRefused() {
        $request = $this->createForgedCallback();
        $factory = new WebToPay_SignedOnlyTest_PasswordSignerFactory(array('projectId' => 123, 'signedOnly' => true));
        $validators = array(
            'WebToPay_Exception_Configuration' => $this->createValidator(new WebToPay_Sign_SS1SignChecker(self::PASSWORD)),
            'WebToPay_Exception_Callback' => $this->createValidator(new WebToPay_SignedOnlyTest_WrappedSigner()),
        );
        foreach ($validators as $class => $validator) {
            $this->assertInstanceOf($class, $this->getError(function () use ($validator, $request) {
                $validator->validateAndParseData($request);
            }));
        }
        $this->assertInstanceOf('WebToPay_Exception_Configuration', $this->getError(function () use ($factory, $request) {
            $factory->validateAndParseData($request);
        }));
    }

    public function testFactoryRefusesUnsignedCallbacksWhenASubclassDropsTheOption() {
        $factory = new WebToPay_SignedOnlyTest_OldValidatorFactory(array('projectId' => 123, 'signedOnly' => true));
        foreach ($this->getUnsignedCallbacks() as $request) {
            $error = $this->getError(function () use ($factory, $request) {
                $factory->validateAndParseData($request);
            });
            $this->assertSame(WebToPayException::E_MISSING_SIGNATURE, $error->getCode());
        }
        $forged = $this->createForgedCallback();
        $this->assertInstanceOf('WebToPay_Exception_Callback', $this->getError(function () use ($factory, $forged) {
            $factory->validateAndParseData($forged);
        }));
    }

    public function testCheckResponseReadsTheOptionFromArraysAndObjects() {
        $request = array('data' => $this->createData());
        foreach (array(
            WebToPayException::E_MISSING_SIGNATURE => array('signed_only' => true),
            0 => array('signedOnly' => true),
        ) as $code => $option) {
            $settings = $option + array('projectid' => 123, 'sign_password' => self::PASSWORD);
            foreach (array($settings, new ArrayObject($settings), new WebToPay_SignedOnlyTest_Settings($settings)) as $userData) {
                $error = $this->getError(function () use ($request, $userData) {
                    WebToPay::checkResponse($request, $userData);
                });
                $this->assertSame($code, $error->getCode());
                $this->assertInstanceOf(
                    $code === 0 ? 'WebToPay_Exception_Configuration' : 'WebToPay_Exception_Callback',
                    $error
                );
            }
        }
    }

    public function testFactoryRefusesInvalidOptions() {
        $request = $this->createForgedCallback();
        foreach (array('false', 'off', '', 0, null) as $option) {
            $this->assertRefusesConfiguration(array('signedOnly' => $option), $request);
        }
        $this->assertRefusesConfiguration(array('signed_only' => true), $request);
    }

    public function testValidatorTreatsEveryValueExceptFalseAsSignedOnly() {
        $signer = $this->getMockBuilder('WebToPay_Sign_SignCheckerInterface')->getMock();
        foreach (array('', 0, null, 'false') as $option) {
            $validator = $this->createValidator($signer, self::PASSWORD, $option);
            $request = array('data' => $this->createData());
            $error = $this->getError(function () use ($validator, $request) {
                $validator->validateAndParseData($request);
            });
            $this->assertSame(WebToPayException::E_MISSING_SIGNATURE, $error->getCode());
        }
    }

    private function assertRefusesConfiguration(array $configuration, array $request) {
        $factory = new WebToPay_SignedOnlyTest_PasswordSignerFactory(array('projectId' => 123) + $configuration);
        $this->assertInstanceOf('WebToPay_Exception_Configuration', $this->getError(function () use ($factory, $request) {
            $factory->validateAndParseData($request);
        }));
        $this->assertInstanceOf('WebToPay_Exception_Configuration', $this->getError(function () use ($factory) {
            $factory->getCallbackValidator();
        }));
    }
}
