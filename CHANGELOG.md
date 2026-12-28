Version history
===============
Version 1.10.0 – unreleased

**Breaking changes – read before you update**

- Composer ranges such as `^1.6` and `^1.8` can install 1.10.0. PHP 5.4.8 or later, OpenSSL, and JSON are required. A signed callback now needs a valid `ss4` and `ss4_kid`. Encrypted callbacks rely on the project password alone. Keep it secret. Decryption requires PHP 7.1 or later. To stay on 1.8.x while preparing your handlers, use `composer require webtopay/libwebtopay:"~1.8.1"` before your next update.
- Prepare every integration on the project for ss4 before the first live 4.0 request or setting change. A signed live request can mark the project automatically. Test a new order with `test=1` on production. A repeat request omits `test` and can mark the project. Restore the previous *Allow test payments* setting after testing. Save *Used documentation version* as 4.0, then activate all prepared handlers immediately. Check for full or partial refunds before repeating a payment confirmation in *Received payments*. A late status 1 alone is insufficient for fulfilment. Reconcile missed SMS messages separately against Paysera records. See [Callback signatures](README.md#callback-signatures).
- Legacy signatures can stop before the planned 30 June 2027 cutoff. While enabled, signed requests from 1.6 get ss1 and ss2 on callbacks, plus ss3 from 1.9. Keep an ss4 handler if you roll back the shop. Lowering the setting alone cannot guarantee legacy delivery.
- `WebToPay::VERSION` now identifies request protocol 4.0.0, also available as `PROTOCOL_VERSION`. `LIBRARY_VERSION` identifies release 1.10.0. Logs show both versions. Callbacks include request_amount, request_currency, pay_amount, and pay_currency. Process refunds (status 5) separately with `validateAndParseData()`. Only status 1 confirms payment. `checkResponse()` rejects refunds.
- The demo saves payments and refunds under a lock before acknowledging them. It holds late confirmations for review if a refund arrived first. It logs status 4 reports for reconciliation and records repeated SMS IDs only once. Check the log for identical refunds to reconcile. The optional library log includes validated IDs and private diagnostics. The deprecated `checkResponse()` logs `ERR` for every Checkout status other than 1, including a valid status 5 refund. Keep logs outside the web root. Saved public key lists are no longer ignored by Git.
- `WebToPay_Factory` no longer has the protected `$signer` and `$callbackValidator` properties. Override `getSigner()` or `createSigner()` to supply a checker. A reused validator downloads the list again after 5 minutes, or keeps the original list if you use a saved list. With `signedOnly` the library downloads the list when it checks a signature, so download errors come from `validateAndParseData()`. Switching environments resets dependent services. Set `callbackSigningKeys` for custom routes. The legacy `publicKey` route no longer supplies callback keys.
- Key downloads bypass `WebToPay_WebClient::get()` and custom URL builders. For a proxy, override `getKeyMaterial()` and verify the HTTPS certificate and hostname, or use a saved list. Set the `callbackSigningKeys` route for a custom address. Overriding `getUrlBuilder()` does not change it.
- Set `caFile` for a custom CA bundle for key downloads only. Use separate files for `callbackSigningKeysFile` (production) and `sandboxCallbackSigningKeysFile` (sandbox). Partial route overrides preserve the other defaults.
- `getKeyMaterial()` requires HTTPS and HTTP 200. Its time budgets are 5 seconds to connect and 10 seconds total. Payment method and SMS requests through `get()` allow 30 seconds to connect and 60 seconds total. DNS lookup can exceed the connection timeout and TLS setup can add time. The client retries a temporary key download failure at most once within the same budget. An SMS timeout or incomplete response leaves delivery uncertain. Check delivery before retrying.
- Transport errors, non-200 HTTP responses, and incomplete responses with a declared length raise `E_SERVICE`. Missing signature fields on signed callbacks raise `E_MISSING_SIGNATURE`. With the option to accept only signed callbacks, a callback without any signature field raises it too. An unknown key ID raises `E_UNKNOWN_KEY_ID`. The error includes the age of a saved list if available.
- Encrypted callbacks accept `null` or empty strings for absent signature fields. Failed decryption raises `WebToPay_Exception_Callback` with code `E_DECRYPTION`.
- A failed download or a remote list without usable keys raises `WebToPayException::E_SERVICE`. An empty list never enables legacy signatures. Invalid or duplicate entries do not prevent verification with another valid key.

**New option**

- Accept only callbacks signed by Paysera: pass `true` as the fourth argument of `WebToPay::validateAndParseData()`, set `'signedOnly' => true` in the `WebToPay_Factory` configuration, or add `'signed_only' => true` to the second argument of `WebToPay::checkResponse()`. It is off by default. Turn it on last: prepare every handler for ss4, save *Used documentation version* as 4.0, turn off *Send data encrypted*, and verify a signed callback on every integration first. See [Accept only signed callbacks](README.md#accept-only-signed-callbacks).
- `WebToPay::validateAndParseData()` has a fourth parameter. A `WebToPay` subclass that overrides it with three parameters causes a fatal error on PHP 8, even when the option is off. Add the parameter. A `WebToPay_Factory` subclass that overrides `getCallbackValidator()` must pass the option as the fifth argument of the validator. With the option on, the validator refuses `WebToPay_Sign_SS1SignChecker`. A custom checker must verify Paysera's public key signature.
- Reuse the downloaded key list between callbacks: set `keyCacheDirectory` in the `WebToPay_Factory` configuration. It is off by default. A saved list takes precedence. See [Reusing the downloaded list](README.md#reusing-the-downloaded-list).

### Release order for maintainers

1. Before merging or tagging, verify that ordinary merchants can select and save documentation version 4.0 in production. Notify affected projects about the setting, shared projects, and status 5 refunds. Confirm that affected 1.x users received the separate warning about automatic Composer upgrades. Version 3.1.8 is already available for 3.x users. It requires HTTPS for legacy public key downloads and cannot verify ss4.
2. For the first key, enable signing on every sender before publishing. Verify both production and sandbox return HTTP 200 with a usable list. Verify a real signed test callback against each environment's list and monitor both URLs for outages, unusable keys and duplicate IDs before merging or tagging. Confirm alert delivery for both URLs.
3. Check that `WebToPay.php` matches `src` with `php check-bundle.php`. Date this entry at release, tag 1.10.0 and verify the version on Packagist. Refresh the OpenCart 2.3 copy from the final release and verify it byte for byte before releasing the plugin.
4. Keep signing and both lists available during rollback. Restore the last working signer and matching public keys on every sender. Reload long-running workers and verify real callbacks against both lists. Emptying a list or restoring only legacy signatures breaks these clients. For planned rotations, notify affected merchants of the switch time and publish the next key first. Allow at least five minutes for caches and then one full scheduled refresh interval for saved lists. Verify the refresh and check callbacks against the new key before switching senders. Retain the previous key during the transition.
5. Send the legacy signature retirement notice once 4.0.0 and 1.10.0 are on Packagist and the live signing key is available. Verify migration before retiring legacy signatures. After retirement 3.x and 1.8.1 cannot validate signed callbacks.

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
