Version history
===============
Version 4.0.0 - unreleased

**Breaking changes – read before you update**

- By default the library accepts only callbacks signed by Paysera and refuses encrypted ones with code `E_MISSING_SIGNATURE`. If *Send data encrypted* is on, do not turn it off first. Update with `signedOnly` off on every integration, turn the setting off, verify a signed callback, then remove the `false`. Follow [Accept only signed callbacks](README.md#accept-only-signed-callbacks). To keep accepting encrypted callbacks, pass `false` as the fourth argument of `WebToPay::validateAndParseData()` or set `'signedOnly' => false` in the `WebToPay_Factory` configuration. Set it on every call and every factory that handles callbacks or `accepturl` return data. The value must be a literal boolean.
- `WebToPay::validateAndParseData()` has a fourth parameter. A `WebToPay` subclass that overrides it with three parameters causes a fatal error on PHP 8. Add the parameter. A `WebToPay_Factory` subclass that overrides `getCallbackValidator()` must pass `isSignedOnly()` as the fifth argument of the validator. Otherwise it ignores `'signedOnly' => false`. With `signedOnly` on, the validator refuses `WebToPay_Sign_SS1SignChecker`. A custom checker must verify Paysera's public key signature.
- PHP 7.4 or later, OpenSSL, and JSON are required. A signed callback now needs a valid `ss4` and `ss4_kid`. Encrypted callbacks rely on the project password alone. Keep it secret.
- Prepare every integration on the project for ss4 before the first live 4.0 request or setting change. A signed live request can mark the project automatically. Test a new order with `test=1` on production. A repeat request omits `test` and can mark the project. Restore the previous *Allow test payments* setting after testing. Save *Used documentation version* as 4.0, then activate all prepared handlers immediately. Check for full or partial refunds before repeating a payment confirmation in *Received payments*. A late status 1 alone is insufficient for fulfilment. Reconcile missed SMS messages separately against Paysera records. See [Callback signatures](README.md#callback-signatures).
- Legacy signatures can stop before the planned 30 June 2027 cutoff. While enabled, signed requests from 1.6 get ss1 and ss2 on callbacks, plus ss3 from 1.9. Keep an ss4 handler if you roll back the shop. Lowering the setting alone cannot guarantee legacy delivery.
- Refunds (status 5) use the same signature rules as payments. Record the refund separately. Only status 1 confirms payment.
- Fixed `src/includes.php`. The payment method cache keeps only the last populated list by URL. A null currency defaults to EUR. Invalid payment XML now raises `E_SERVICE` instead of code 0 and the message includes the URL.
- `WebToPay_Factory` no longer has the protected `$signer` and `$callbackValidator` properties. Override `getSigner()` to supply a checker. The library loads the key list when it checks a signature, so key list errors come from `validateAndParseData()`. If `signedOnly` is off, they still come from `getCallbackValidator()`. A reused validator downloads the list again after 5 minutes. Switching environments resets dependent services. Set `callbackSigningKeys` for custom routes. The legacy `publicKey` route no longer supplies callback keys.
- `WebToPay_WebClient::request()` is now private. Override `get()` for ordinary requests or `getKeyMaterial()` for keys. `openSocket()` and `getContentFromSocket()` remain protected. The connection and `Host` header now use the configured port. The client refuses a response with an incorrect `Content-Length`.
- `getKeyMaterial()` requires HTTPS and HTTP 200. Its time budgets are 5 seconds to connect and 10 seconds total. Payment method and SMS requests through `get()` allow 30 seconds to connect and 60 seconds total. DNS lookup can exceed the connection timeout and TLS setup can add time. An SMS timeout leaves delivery uncertain. Check delivery before retrying.
- Transport errors now raise `E_SERVICE`. An unknown signing key ID raises `E_UNKNOWN_KEY_ID`. A callback without `ss4` or `ss4_kid` raises `E_MISSING_SIGNATURE`.
- With `signedOnly` off, encrypted callbacks accept `null` or empty strings for absent signature fields. Failed decryption raises `WebToPay_Exception_Callback` with code `E_DECRYPTION`.
- Repeat requests preserve string order IDs, including leading zeros. Subclasses overriding `buildRepeatRequest()` or `buildRepeatRequestUrlFromOrderId()` need to accept both strings and integers. `WebToPay::smsAnswer()` also accepts an integer written as a decimal string, such as `'123'`. Invalid ID types raise `WebToPay_Exception_Validation`.
- The client stops reading once the complete `Content-Length` arrives. Connection errors include TLS diagnostics. SMS logs now show the ID, error code, and failure category. They omit message text and server responses.
- Directly constructed validators require a nonempty project password and `false` as the fifth argument to decrypt callbacks. PHP 8.2 and later hide payment request arrays in exception traces from the static request methods.
- A failed download or a remote list without usable keys raises `WebToPayException::E_SERVICE`. An empty list never enables legacy signatures. Invalid or duplicate entries do not prevent verification with another valid key.

**New option**

- Reuse the key list between callbacks: set `keyCacheDirectory` in the `WebToPay_Factory` configuration or the `KEY_CACHE_DIRECTORY` environment variable. It is off by default. See [Keys and errors](README.md#keys-and-errors).

### Release order for maintainers

1. Before merging or tagging, verify that ordinary merchants can select and save documentation version 4.0 in production. Verify that they can turn off *Send data encrypted* themselves. Notify affected projects about the setting, shared projects, and status 5 refunds. Notify projects with *Send data encrypted* on about the new default and the order of steps. Confirm that affected 1.x users received the separate warning about automatic Composer upgrades. Version 3.1.8 is already available for 3.x users. It requires HTTPS for legacy public key downloads and cannot verify ss4.
2. For the first key, enable signing on every sender before publishing. Verify both production and sandbox return HTTP 200 with a usable list. Verify a real signed test callback against each environment's list, and one from a project switched from encrypted to signed callbacks. Then monitor both URLs for outages, unusable keys and duplicate IDs before merging or tagging.
3. Check that `WebToPay.php` matches `src` with `php check-bundle.php`. Date this entry at release, tag 4.0.0 and verify the version on Packagist. Keep the 0.2.x checkout SDK facade on libwebtopay 3.x until dependent plugins pass both `ss4` and `ss4_kid` and the facade exposes `signedOnly`.
4. Keep signing and both lists available during rollback. Restore the last working signer and matching public keys on every sender. Reload long-running workers and verify real callbacks against both lists. Emptying a list or restoring only legacy signatures breaks these clients. For later rotations, publish the next key before using it and retain the previous key during the transition.
5. Send the legacy signature retirement notice once 4.0.0 and 1.10.0 are on Packagist and the live signing key is available. Verify migration before retiring legacy signatures. After retirement 3.x and 1.8.1 cannot validate signed callbacks.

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
