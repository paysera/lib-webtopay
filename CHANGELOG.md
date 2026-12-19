Version history
===============
Version 4.0.0 - unreleased
    * added the SS4 signature: a callback signed with a key from https://www.paysera.com/download/callback-signing-keys.json (RSA-3072 RS256 by default), identified by ss4_kid
    * BC break: once that list holds a key, only ss4 is checked; a callback without ss4 is refused, so the request can no longer choose the weaker ss2 or ss3
    * prepare every callback handler on a shared project to accept ss4 before activation; then activate the prepared 4.0.0 library or custom ss4 handler upgrades together with setting Used documentation version to 4.0 in the Paysera project settings, which adds ss4 to every signed callback of the project, including callbacks of earlier payments and refunds
    * until 2027-06-30, Paysera sends ss1 and ss2, and ss3 for requests from version 1.9 or later, beside ss4 for callbacks that have not switched to strong callbacks; after the project is marked for strong callbacks, it may omit the legacy signatures immediately, including for SMS callbacks and callbacks without a request version, so a handler that still depends on a legacy signature can break and a 3.x rollback can break callbacks
    * if you override routes for a staging or mock setup, override the callbackSigningKeys route too; otherwise the production key list is used and callbacks signed only with ss2 or ss3 are refused once a key is published
    * a key list entry whose public_key is not a PEM public key refuses only the callbacks signed with its kid
    * BC break: a key list that cannot be read stops the check instead of falling back to ss2 or ss3
    * the key list is downloaded like the public key since 3.1.8: over https only, and only from an HTTP 200 answer; otherwise the check stops with WebToPay_Exception_Configuration (not https) or a WebToPayException with code E_SERVICE that names the URL and the status line, e.g. "https://www.paysera.com/download/callback-signing-keys.json did not answer HTTP 200: HTTP/1.1 404 Not Found"
    * BC break: the OpenSSL extension is required; the MD5 SS1 fallback without OpenSSL is removed
    * fixed src/includes.php, which included the renamed SS2SignChecker.php and did not include EnvReader.php

Version 3.1.8 - 2026-12-12
    * Security: download the callback public key only over https. A public key route with the http scheme, with no scheme (`//host/...`) or with no host is refused with WebToPay_Exception_Configuration before any connection is made
    * Security: accept the downloaded public key only from an HTTP 200 answer, and only when it is a PEM block that parses as a public key; otherwise WebToPayException is thrown
    * The public key is downloaded with the new WebToPay_WebClient::getKeyMaterial(), not with get(): a web client subclass that overrides only get() no longer handles this download
    * Use TLS for an `https` URL in any letter case (`HTTPS://...` connected to port 80 without TLS before)

Version 3.1.7 - 2026-12-03
    * Mark the $default parameter of WebToPay_EnvReader::getAsString() as explicitly nullable, removing the PHP 8.4+ deprecation notice
    * Set WebToPay::VERSION in src/WebToPay.php to the package version (it still said 3.1.5 in 3.1.6)
    * Rebuild the single-file WebToPay.php: in 3.1.6 it missed the WebToPay_WebClient fix of 3.1.6

Version 3.1.6 - 2026-07-14
    * Throw a catchable WebToPayException when the HTTP response has no header separator, instead of a fatal TypeError on PHP 8

Version 3.1.5 - 2025-08-04
    * Update payment methods endpoint url

Version 3.1.4 - 2025-07-31
    * Fix lib-webtopay class VERSION constant mismatching composer package version

Version 3.1.3 - 2025-07-07
    * Fix 3.x regression in UrlBuilder::buildForPaymentsMethodList when amount is null. Parameter must not be passed

Version 3.1.2   - 2025-07-01

    * added support for SS3 SHA256 signature verification
    * BC break: WebToPay_Sign_SS2SignChecker class has been renamed to WebToPay_Sign_SSOpenSslSignChecker

Version 3.1.1   - 2024-01-02

    * provide detailed error messages for request verification with OpenSSL sign

Version 3.1.0   - 2024-06-27

    * added possibility to define Paysera routes in environment variables

Version 3.0.0   - 2024-04-30

    * increased minimal PHP version to 7.4
    * the code was brought up to date with the latest PHP versions and standards
    * removed deprecated methods
    * removed unused code
    * fixed some bugs

Version 2.0.1   - 2023-10-19

    * fixed versioning texts at changelog

Version 2.0     - 2023-10-13

    * added amount support for payment method list request

Version 1.8.1   - 2023-05-09

    * fixed TLS at certificate URLs

Version 1.8     - 2022-04-13

    * added callback data decryption functionality

Version 1.7     - 2022-04-11

    * added support for PHP 8.0+

Version 1.6     - 2012-04-12

    * refactored WebToPay class to separate non-static classes
    * changed request signing and callback processing - now using base64 encoding
    * removed some public WebToPay methods

Version 1.5     - 2012-02-08

    * added API for getting available payment methods
    * refactored old example and added another one

Version 1.5		- 2011-10-13

	* updated SS1 to SS1 v2 (SS1 obsolete and not available in 1.5)
	* force to use SS2 if OpenSSL available
	* added time_limit parameter

Version 1.4		- 2011-07-01

	* added WebToPay::getPaymentUrl()

Version 1.4		- 2011-06-15

	* WebToPay::getXML() fix

Version 1.4		- 2011-05-30

	* small refactoring

Version 1.4		- 2011-05-26

	* added methods which enables user to download payment method list

Version 1.4		- 2011-03-28

	* added 'RequestID'

Version 1.3.2   - 2010-08-18

    * country validation fix

Version 1.3.1   - 2010-08-16

    * projectid is required in checkResponse() in 1.3.1 version

Version 1.3     - 2010-06-14

    * 'sign' parameter now supports utf-8
    * WebToPay::buildRepeatRequest() added
    * more unit-tests added

Version 1.2.5   - 2010-06-14

    * removed response checking by parameters specifications, now response is
      checked only against SS1/SS2 security checks


Version 1.2.4   - 2010-05-20

    * 0x14 error code added
    * sign is required

Version 1.2.3   - 2010-05-13

    * OpenSSL verification fixes to work correctly with different OpenSSL versions
    * PHP5 syntax fixes: non-static method changed to static as they should be
    * demo fixes to handle correctly magic quotes

Version 1.2.2   - 2010-05-11

    * ignore third version number when comparing version numbers
    * checks for openssl library version, use SS2 only with 0.9.8 and greather version of openssl
    * demo response url fix

Version 1.2.1   - 2010-05-10

    * orderid, amount and currency are not required in checkResponse()
    * orderid no longer is restricted to only digits, now characters ar accepted
    * posibility to toggle SS2 checking
    * improved unit testing

Version 1.2     - 2010-04-14

    * introduced library versioning
    * mikro payments support

Version 1.1     - 2010-04-14

    * merchantid is deprecated, projectid should be used instead
    * SS1 checking added

Version 1.0     - 2010-01-21

    * Initial release
