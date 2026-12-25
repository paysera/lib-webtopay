Version history
===============
Version 1.10.0 – unreleased

**Breaking changes – read before you update**

- Composer ranges such as `^1.6` and `^1.8` can install 1.10.0. PHP 5.4.8 or later, OpenSSL, and JSON are required. A signed callback now needs a valid `ss4` and `ss4_kid`. Encrypted callbacks rely on the project password alone. Keep it secret. Decryption requires PHP 7.1 or later.
- Prepare every integration on the project for ss4 before the first live 4.0 request or setting change. A signed live request can mark the project automatically. Test Checkout Classic on production with `test=1` and the production key list. Restore the previous *Allow test payments* setting after testing. Save *Used documentation version* as 4.0, then activate all prepared handlers immediately. Repeat only missed payment confirmations in *Received payments*. Reconcile missed refunds against Paysera's records. See [Callback signatures](README.md#callback-signatures).
- Legacy signatures can stop before the planned 30 June 2027 cutoff. While enabled, signed requests from 1.6 get ss1 and ss2 on callbacks, plus ss3 from 1.9. Keep an ss4 handler if you roll back the shop. Lowering the setting alone cannot guarantee legacy delivery.
- Requests now use protocol 4.0.0. Callbacks include request_amount, request_currency, pay_amount, and pay_currency. Process refunds (status 5) separately with `validateAndParseData()`. Only status 1 confirms payment. `checkResponse()` rejects refunds.
- The demo records refund notifications. Error responses and logs omit callback payloads and local paths. Saved public key lists are no longer ignored by Git.
- Each `getCallbackValidator()` reads the list again. Switching environments resets dependent services. Set `callbackSigningKeys` for custom routes. The legacy `publicKey` route is no longer used for callbacks.
- Only HTTPS and HTTP 200 are accepted by `getKeyMaterial()`. Overrides of `get()` do not affect key downloads. Key downloads allow 5 seconds to connect and 10 seconds in total. Payment method and SMS requests allow 30 seconds to connect and 60 seconds in total. Use `caFile` for a custom CA bundle or `callbackSigningKeysFile` for a saved list.
- A failed download or a remote list without usable keys raises `WebToPayException::E_SERVICE`. An empty list never enables legacy signatures. Invalid or duplicate entries do not prevent verification with another valid key.

### Release order for maintainers

1. Confirm that 3.1.8 is available. Notify affected projects about the setting, shared projects, and status 5 refunds before tagging.
2. For the first key, enable signing on every sender before publishing. Verify both production and sandbox return HTTP 200 with a usable list. Verify a real signed test callback against each environment's list and enable alerts on both URLs before merging or tagging.
3. Check that `WebToPay.php` matches `src` with `php check-bundle.php`. Date this entry at release, tag 1.10.0 and verify the version on Packagist. Refresh the OpenCart 2.3 copy from the final release and verify it byte for byte before releasing the plugin.
4. Keep signing and both lists available during rollback. Restore the last working signer and matching public keys on every sender. Reload long-running workers and verify real callbacks against both lists. Emptying a list or restoring only legacy signatures breaks these clients. For later rotations, publish the next key before using it and retain the previous key during the transition.
5. Verify migration before retiring legacy signatures. After retirement 3.x and 1.8.1 cannot validate signed callbacks.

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
