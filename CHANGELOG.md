Version history
===============
Version 1.10.0  - 2026-12-02

    * checks the ss4 callback signature once Paysera publishes a key in the callback signing key list
    * payment requests carry version 4.0.0, so Paysera adds ss4 to their callbacks
    * callbacks of these requests also carry ss3, request_amount, request_currency, pay_amount and pay_currency, and a refund sends a callback with status 5; check status before you mark an order as paid
    * set Used documentation version to 4.0 in the Paysera project settings before you deploy: with it, Paysera adds ss4 to every signed callback of the project; without it, callbacks of older payments and refunds can come without ss4 and are refused
    * every callback check reads the key list first, an encrypted callback included; a list that cannot be read refuses the callback
    * a saved callback signing key list can replace the download
    * keys are fetched only over https, with the server certificate and host name verified; curl below PHP 5.6
    * a `caFile` factory option names the CA bundle
    * a key download waits at most 10 seconds for a connection and 20 seconds in total; a connection that fails before TLS is not tried again with the other CA bundles
    * a key list entry whose public_key is not a PEM public key refuses only the callbacks signed with its kid, as in 4.0.0
    * key downloads use WebClient::getKeyMaterial(); an override of WebClient::get() no longer applies to them
    * an encrypted callback is refused when no project password is configured
    * decrypting an encrypted callback needs PHP 7.1 or later; on older PHP versions it is refused
    * the OpenSSL and JSON extensions are required to check callbacks
    * WebToPay::VERSION is the protocol version sent in requests, now 4.0.0
    * runs on PHP 5.4.8

Version 1.8.1     - 2023-05-09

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
