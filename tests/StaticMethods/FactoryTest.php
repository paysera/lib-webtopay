<?php

declare(strict_types=1);

if (!class_exists(AbstractTestCase::class)) {
    include(dirname(__FILE__) . '/AbstractTestCase.php');
}

class StaticMethods_FactoryCase extends AbstractTestCase
{
    protected WebToPay_Factory $factory;

    protected WebToPay_Factory $factoryWithoutPasswordInConfiguration;

    /**
     * Sets up this test
     */
    public function setUp(): void
    {
        $this->factory = new WebToPay_Factory([
            'projectId' => 123,
            'password' => 'abc',
        ]);

        $this->factoryWithoutPasswordInConfiguration = new WebToPay_Factory([
            'projectId' => 123,
        ]);
    }

    /**
     * Tests getCallbackValidator
     *
     * @throws ReflectionException
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetCallbackValidator_CorrectConfiguration_OpenSslExists()
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(true);

        $validator = $this->factory->getCallbackValidator();
        $this->assertSame($validator, $this->factory->getCallbackValidator());

        $reflectionClass = new \ReflectionClass($validator);
        $reflectionProperty = $reflectionClass->getProperty('signer');
        $reflectionProperty->setAccessible(true);

        $this->assertInstanceOf(
            WebToPay_Sign_DownloadedKeySignChecker::class,
            $reflectionProperty->getValue($validator)
        );
    }

    /**
     * Tests getCallbackValidator
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function getDownloadsThatAreNotPublicKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'html page' => ['<html><body>Not found</body></html>'];
        yield 'broken PEM' => ["-----BEGIN PUBLIC KEY-----\nnot base64\n-----END PUBLIC KEY-----"];
        $keyFile = (string) tempnam(sys_get_temp_dir(), 'webtopay-key');
        file_put_contents($keyFile, $this->createPublicKey());
        yield 'path to a local public key file' => ['file://' . $keyFile];
    }

    /**
     * @throws ReflectionException
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetCallbackValidator_CorrectConfiguration_OpenSslExists_DownloadedPublicKey()
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(true);

        $webClientMock = $this->createMock(WebToPay_WebClient::class);
        $webClientMock->expects($this->never())->method('get');
        $webClientMock->expects($this->once())
            ->method('getKeyMaterial')
            ->with('https://www.paysera.com/download/public.key')
            ->willReturn($this->createPublicKey());

        $factoryMock = $this->getMockBuilder(WebToPay_Factory::class)
            ->setConstructorArgs([['projectId' => 123, 'password' => 'abc']])
            ->onlyMethods(['getWebClient'])
            ->getMock();
        $factoryMock->method('getWebClient')->willReturn($webClientMock);

        $validator = $factoryMock->getCallbackValidator();

        $reflectionProperty = (new ReflectionClass($validator))->getProperty('signer');
        $reflectionProperty->setAccessible(true);
        $this->assertInstanceOf(WebToPay_Sign_DownloadedKeySignChecker::class, $reflectionProperty->getValue($validator));
    }

    private function createPublicKey(): string
    {
        return openssl_pkey_get_details(
            openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])
        )['key'];
    }

    /**
     * @dataProvider getDownloadsThatAreNotPublicKeys
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetCallbackValidator_CorrectConfiguration_OpenSslExists_NoPublicKey(string $download)
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(true);

        $webClientMock = $this->createMock(WebToPay_WebClient::class);
        $webClientMock->expects($this->once())
            ->method('getKeyMaterial')
            ->with('https://www.paysera.com/download/public.key')
            ->willReturn($download);

        $factoryMock = $this->getMockBuilder(WebToPay_Factory::class)
            ->setConstructorArgs([['projectId' => 123, 'password' => 'abc']])
            ->onlyMethods(['getWebClient'])
            ->getMock();
        $factoryMock->expects($this->once())
            ->method('getWebClient')
            ->willReturn($webClientMock);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionMessage('Cannot download public key from WebToPay website');
        $factoryMock->getCallbackValidator();
    }

    /**
     * Tests getCallbackValidator
     *
     * @throws ReflectionException
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetCallbackValidator_CorrectConfiguration_OpenSslDoesNotExist()
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(false);

        $validator = $this->factory->getCallbackValidator();
        $this->assertSame($validator, $this->factory->getCallbackValidator());

        $reflectionClass = new \ReflectionClass($validator);
        $reflectionProperty = $reflectionClass->getProperty('signer');
        $reflectionProperty->setAccessible(true);

        $this->assertInstanceOf(
            WebToPay_Sign_SS1SignChecker::class,
            $reflectionProperty->getValue($validator)
        );
    }

    /**
     * Tests getCallbackValidator
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Configuration
     */
    public function testGetCallbackValidator_ConfigurationDoesNotContainPassword_OpenSslDoesNotExist()
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(false);

        $this->expectException(WebToPay_Exception_Configuration::class);
        $this->expectExceptionMessage('You have to provide project password if OpenSSL is unavailable');
        $this->factoryWithoutPasswordInConfiguration->getCallbackValidator();
    }

    public function testSignedOnlyRequiresOpenSsl(): void
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn(false);

        $this->expectException(WebToPay_Exception_Configuration::class);
        $this->expectExceptionMessage('The OpenSSL extension is required to accept only callbacks signed by Paysera');
        (new WebToPay_Factory(['projectId' => 123, 'password' => 'abc', 'signedOnly' => true]))->getCallbackValidator();
    }
}
