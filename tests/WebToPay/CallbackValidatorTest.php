<?php

use PHPUnit\Framework\TestCase;

/**
 * Test for class WebToPay_CallbackValidator
 */
class WebToPay_CallbackValidatorTest extends TestCase {

    const PROJECT_PASSWORD = 'pass';

    /**
     * @var WebToPay_Sign_SignCheckerInterface
     */
    protected $signer;

    /**
     * @var WebToPay_Util
     */
    protected $util;

    /**
     * @var WebToPay_CallbackValidator
     */
    protected $validator;

    /** @before */
    public function createValidator() {
        $this->signer = $this->getMockBuilder('WebToPay_Sign_SignCheckerInterface')->getMock();
        $this->util = $this->getMockBuilder('WebToPay_Util')->getMock();
        $this->validator = new WebToPay_CallbackValidator(123, $this->signer, $this->util, self::PROJECT_PASSWORD);
    }

    private function assertRefused(array $request, $message, $code = 0) {
        try {
            $this->validator->validateAndParseData($request);
            $this->fail('The callback was accepted');
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertSame($code, $exception->getCode());
        }
    }

    public function testNonStringFieldsAreRefusedBeforeDecodingOrCheckingSignatures() {
        $this->util->expects($this->never())->method($this->anything());
        $this->signer->expects($this->never())->method('checkSign');
        foreach (array('data', 'ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid') as $field) {
            $request = array('data' => 'abcdef');
            $request[$field] = array('x');
            $this->assertRefused($request, '"' . $field . '" parameter must be a string');
        }
    }

    public function testSignaturePlaceholdersLeaveEncryptedDataUnsigned() {
        $this->signer->expects($this->never())->method('checkSign');
        $this->util->method('decodeSafeUrlBase64')->willReturn('ciphertext');
        $this->util->expects($this->exactly(2))->method('decryptGCM')->willReturn('projectid=123');
        $this->util->method('parseHttpQuery')->willReturn(array('projectid' => '123'));
        foreach (array(null, '') as $placeholder) {
            $fields = array_fill_keys(array('ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid'), $placeholder);
            $data = $this->validator->validateAndParseData(array('data' => 'encoded') + $fields);
            $this->assertSame('123', $data['projectid']);
        }
    }

    public function testNonemptyFieldStillRequiresSignatureVerification() {
        $fields = array('ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid');
        $this->signer->expects($this->exactly(count($fields)))->method('checkSign')->willReturn(false);
        $this->util->expects($this->never())->method('decryptGCM');
        foreach ($fields as $field) {
            $this->assertRefused(
                array($field => '0') + array('data' => 'encoded', 'ss4' => ''),
                'Invalid sign parameters, check $_GET length limit'
            );
        }
    }

    public function testSs3AndKeyIdAreTreatedAsSignatureFields() {
        $this->signer->expects($this->exactly(2))->method('checkSign')->will($this->returnValue(false));
        $this->util->expects($this->never())->method($this->anything());
        foreach (array('ss3', 'ss4_kid') as $field) {
            $this->assertRefused(
                array('data' => 'abcdef', $field => 'x'),
                'Invalid sign parameters, check $_GET length limit'
            );
        }
    }

    /**
     * Exception should be thrown on invalid sign
     */
    public function testValidateAndParseDataWithInvalidSign() {
        $request = array('data' => 'abcdef', 'sign' => 'qwerty', 'ss1'=> 'zxcvb');

        $this->signer->expects($this->once())->method('checkSign')->with($request)->will($this->returnValue(false));
        $this->util->expects($this->never())->method($this->anything());

        $this->assertRefused($request, 'Invalid sign parameters, check $_GET length limit');
    }

    /**
     * Exception should be thrown if project ID does not match expected one
     */
    public function testValidateAndParseDataWithInvalidProject() {
        $request = array('data' => 'abcdef', 'sign' => 'qwerty', 'ss1' => 'randomChecksum');
        $parsed = array('projectid' => 456);

        $this->signer->expects($this->once())->method('checkSign')->with($request)->will($this->returnValue(true));
        $this->util->expects($this->once())->method('decodeSafeUrlBase64')->with('abcdef')->will($this->returnValue('zxc'));
        $this->util->expects($this->once())->method('parseHttpQuery')->with('zxc')->will($this->returnValue($parsed));

        $this->assertRefused($request, 'Bad projectid: 456, should be: 123', WebToPayException::E_INVALID);
    }

    /**
     * Tests validateAndParseData method with callback data decoding
     */
    public function testValidateAndParseDataWithDecoding() {
        $request = array('data' => 'abcdef', 'sign' => 'qwerty', 'ss1' => 'randomChecksum');
        $parsed = array('projectid' => 123, 'someparam' => 'qwerty123', 'type' => 'micro');

        $this->signer->expects($this->once())->method('checkSign')->with($request)->will($this->returnValue(true));
        $this->util->expects($this->once())->method('decodeSafeUrlBase64')->with('abcdef')->will($this->returnValue('zxc'));
        $this->util->expects($this->once())->method('parseHttpQuery')->with('zxc')->will($this->returnValue($parsed));

        $this->assertEquals($parsed, $this->validator->validateAndParseData($request));
    }

    /**
     * Tests validateAndParseData method with callback data decryption
     */
    public function testValidateAndParseDataWithDecryption() {
        $data = ['firstParam' => 'first', 'secondParam' => 'second', 'projectid' => 123, 'type' => 'macro'];
        $dataString = http_build_query($data);
        $urlSafeEncodedString = 'ASdzxc+awej_lqkweQWesa==';
        $encryptedDataString = 'ASdzxc+awej_lqkweQWesa==';
        $request = array('data' => $encryptedDataString);

        $this->util->expects($this->once())->method('decodeSafeUrlBase64')->with($urlSafeEncodedString)->will($this->returnValue($encryptedDataString));
        $this->util->expects($this->once())->method('decryptGCM')->with($encryptedDataString, self::PROJECT_PASSWORD)->will($this->returnValue($dataString));
        $this->util->expects($this->once())->method('parseHttpQuery')->with($dataString)->will($this->returnValue($data));

        $this->assertEquals($data, $this->validator->validateAndParseData($request));
    }

    /**
     * Exception should be thrown if decryption has failed
     */
    public function testValidateAndParseDataWithDecryptionFailure() {
        $urlSafeEncodedString = 'ASdzxc+awej_lqkweQWesa==';
        $encryptedDataString = 'ASdzxc+awej_lqkweQWesa==';
        $request = array('data' => $encryptedDataString);

        $this->util->expects($this->once())->method('decodeSafeUrlBase64')->with($urlSafeEncodedString)->will($this->returnValue($encryptedDataString));
        $this->util->expects($this->once())->method('decryptGCM')->with($encryptedDataString, self::PROJECT_PASSWORD)->will($this->returnValue(null));
        $this->util->expects($this->never())->method('parseHttpQuery');

        $this->assertRefused($request, 'No signature fields received. Callback data decryption failed.', WebToPayException::E_DECRYPTION);
    }

    /**
     * Tests checkExpectedFields method - it should throw exception (only) when some valus are not as expected or
     * unspecified
     */
    public function testCheckExpectedFields() {
        $exception = null;
        try {
            $this->validator->checkExpectedFields(
                array(
                    'abc' => '123',
                    'def' => '456',
                ),
                array(
                    'def' => 456,
                )
            );
        }  catch (WebToPayException $exception) {
            // empty block, $exception variable is set to exception object
        }
        $this->assertNull($exception);

        $exception = null;
        try {
            $this->validator->checkExpectedFields(
                array(
                    'abc' => '123',
                    'def' => '456',
                ),
                array(
                    'abc' => '123',
                    'non-existing' => '789',
                )
            );
        } catch (WebToPayException $exception) {
            // empty block, $exception variable is set to exception object
        }
        $this->assertNotNull($exception);

        $exception = null;
        try {
            $this->validator->checkExpectedFields(
                array(
                    'abc' => '123',
                    'def' => '456',
                ),
                array(
                    'abc' => '1234',
                )
            );
        } catch (WebToPayException $exception) {
            // empty block, $exception variable is set to exception object
        }
        $this->assertNotNull($exception);
    }
}
