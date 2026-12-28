<?php

declare(strict_types=1);
// @codeCoverageIgnoreStart
if (!class_exists('WebToPay')) {
    include(dirname(__FILE__) . '/WebToPay/Config/Provider/EnvReader.php');
    include(dirname(__FILE__) . '/WebToPay/Config/Routes.php');
    include(dirname(__FILE__) . '/WebToPay/Config/Config.php');
    include(dirname(__FILE__) . '/WebToPay.php');
    include(dirname(__FILE__) . '/WebToPayException.php');
    include(dirname(__FILE__) . '/WebToPay/Exception/Callback.php');
    include(dirname(__FILE__) . '/WebToPay/Exception/Configuration.php');
    include(dirname(__FILE__) . '/WebToPay/Exception/Validation.php');
    include(dirname(__FILE__) . '/WebToPay/Sign/SignCheckerInterface.php');
    include(dirname(__FILE__) . '/WebToPay/Sign/SS1SignChecker.php');
    include(dirname(__FILE__) . '/WebToPay/Sign/SSOpenSslSignChecker.php');
    include(dirname(__FILE__) . '/WebToPay/Sign/SS4SignChecker.php');
    include(dirname(__FILE__) . '/WebToPay/Sign/DownloadedKeySignChecker.php');
    include(dirname(__FILE__) . '/WebToPay/KeyCache.php');
    include(dirname(__FILE__) . '/WebToPay/CallbackValidator.php');
    include(dirname(__FILE__) . '/WebToPay/Factory.php');
    include(dirname(__FILE__) . '/WebToPay/Functions.php');
    include(dirname(__FILE__) . '/WebToPay/PaymentMethod.php');
    include(dirname(__FILE__) . '/WebToPay/PaymentMethodCountry.php');
    include(dirname(__FILE__) . '/WebToPay/PaymentMethodGroup.php');
    include(dirname(__FILE__) . '/WebToPay/PaymentMethodList.php');
    include(dirname(__FILE__) . '/WebToPay/PaymentMethodListProvider.php');
    include(dirname(__FILE__) . '/WebToPay/RequestBuilder.php');
    include(dirname(__FILE__) . '/WebToPay/SmsAnswerSender.php');
    include(dirname(__FILE__) . '/WebToPay/Util.php');
    include(dirname(__FILE__) . '/WebToPay/WebClient.php');
    include(dirname(__FILE__) . '/WebToPay/UrlBuilder.php');
}
// @codeCoverageIgnoreEnd
