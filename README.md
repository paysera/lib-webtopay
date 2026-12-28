lib-webtopay
========

The Checkout API (Payment Gateway API) allows for the collection of online payments with many payment methods. 
The Checkout API is easy to integrate – simply use one of our methods and the checkout processes will be performed 
automatically. The library can be used to check all the necessary security parameters of transferred and received data.
More information can be found in [the documentation](https://developers.paysera.com/en/checkout/basic).

Installation
============

> **Breaking changes – read before you update.** A Composer update with `^1.6` or `^1.8` can install 1.10.0. Handle status 5 refunds separately from payments.
> Prepare every handler on the project before the first live 4.0 request. Save *Used documentation version* as 4.0 before activating the upgrade.
> If you still need 1.8.x, use `composer require webtopay/libwebtopay:"~1.8.1"` before your next update. Keep this constraint until every handler is ready. This version cannot verify ss4.
> Follow [Callback signatures](#callback-signatures) first.

Easiest way to use library is to include merged all-in-one file.
It is located in base libwebtopay directory, "WebToPay.php".
In this case you only need this one file.
Example:
```php
<?php

require_once('WebToPay.php');

// Your code goes here
```
Alternatively, you can use files in the "src" folder.
Either set-up autoloader or include file "includes.php" in "src" directory.
Example:
```php
<?php

require_once('libwebtopay/src/includes.php');

// Your code goes here
```
To install with Composer after release, run

```sh
composer require webtopay/libwebtopay:"^1.10"
```

Version 1.10.0 keeps the 1.6 API and requires PHP 5.4.8 or later with OpenSSL and JSON.

Testing
=======

Run `phpunit` from the repository root. The tests use PHPUnit annotations. The compatibility checks use PHPUnit `4.8.36` on PHP 5.4 and PHPUnit `9.6.22` on PHP 7.4 and 8.4.

Demo
===============

demo_shop is a simple example how you can integrate library to your project.
It also shows how to get payment methods available for your project and specific amount.

Demo needs write permissions to folder /var to function properly.
Set your project ID and password in demo_shop/includes/config.php first. The demo stops with a message until you do.
If you are testing offline, demos will still work, but paysera.com will be unable to send callback to your site - 
you can login to your account and copy-and-paste the callback link in your browser in that case.

Callback signatures
-------------------

For a signed callback the library checks only `ss4` against the key identified by `ss4_kid`. It refuses a signed callback without a valid `ss4`. Encrypted callbacks carry no signature fields and depend on the project password alone. Keep it secret. Paysera encrypts callbacks only if the project uses encryption. Decryption requires PHP 7.1 or later. Older PHP versions refuse encrypted callbacks.

By default the library also accepts encrypted callbacks. To refuse them, see [Accept only signed callbacks](#accept-only-signed-callbacks). The instructions for encrypted callbacks below apply only while that option is off.

For encrypted callbacks, omit the signature fields. The library treats `null` and `''` as absent. Any nonempty value in `ss1`, `ss2`, `ss3`, `ss4`, or `ss4_kid` requires signature verification. A signed callback still needs both `ss4` and `ss4_kid`.

### Accept only signed callbacks

Anyone who knows the project password can create an encrypted callback. To accept only callbacks signed by Paysera, turn the option on:

- Pass `true` as the fourth argument of `WebToPay::validateAndParseData()`.
- Set `'signedOnly' => true` in the `WebToPay_Factory` configuration.
- Add `'signed_only' => true` to the second argument of `WebToPay::checkResponse()`.

The library then refuses a callback without `ss4` and `ss4_kid` with code `E_MISSING_SIGNATURE`. Note the following:

- **Set it everywhere.** Set the option on every call and every factory that handles callbacks or `accepturl` return data, refund workers included. It is not a project-wide setting. If you queue callbacks, first process the encrypted ones that are still in the queue. The option refuses them on every retry.
- **Use a literal boolean.** The library refuses any other type, so convert text settings first.
- **Use the matching name.** The factory refuses `signed_only`, and `checkResponse()` refuses `signedOnly`.
- **Check the version.** The option needs 1.10.0 or later. Older versions ignore it without an error. Check that `WebToPay::LIBRARY_VERSION` exists.
- **Keep callback URLs private.** Signed data is not confidential. `data` is only base64-encoded, so anyone who can read the query string can read the payment and buyer fields. Keep the query strings of the callback and `accepturl` endpoints out of access logs.
- **Custom code.** With the option on, the validator requires `ss4` and `ss4_kid`, ignores `ss1`, and refuses `WebToPay_Sign_SS1SignChecker`. If you supply your own checker, it must verify Paysera's public key signature. A factory subclass that overrides `getCallbackValidator()` must pass the option as the fifth argument of the validator. `$factory->validateAndParseData()` refuses unsigned callbacks and ignores `ss1` even without it. A `WebToPay` subclass that overrides `validateAndParseData()` must add the parameter `$signedOnly = false` and pass it to the parent. Without the parameter, PHP 8 stops with a fatal error when it loads the class, even with the option off.

*Send data encrypted* belongs to the project, so changing it affects every shop, worker, and refund endpoint on the project ID. If it is on, switch in this order:

1. Complete [Switch a project to ss4](#switch-a-project-to-ss4) with the option off on every integration, including *Used documentation version* 4.0. Every handler must forward `data`, `ss4`, and `ss4_kid`.
2. Turn off *Send data encrypted*. Paysera builds every delivery attempt, retries included, with the project's current encryption setting.
3. Verify a signed callback on every integration.
4. Turn the option on.

To go back, first turn `signedOnly` off on every integration. Then you can turn *Send data encrypted* on again or return to an older library. An older library ignores the option without an error. If it supports decryption, it accepts encrypted callbacks again. See also [Rollback](#what-changes-on-a-shared-project).

### Payment and refund status

`WebToPay::LIBRARY_VERSION` is 1.10.0. `WebToPay::VERSION` and `WebToPay::PROTOCOL_VERSION` identify the request protocol, now 4.0.0. Like other requests from 1.9, new orders include `request_amount`, `request_currency`, `pay_amount`, and `pay_currency` in callbacks.

Refunds generate status 5 with `refund_*` fields. `refund_amount` is a decimal amount in `refund_currency`. For a refund of 25 cents, `refund_amount` is `0.25` EUR and can include trailing zeros. The payment field `amount` uses cents. Both `WebToPay::validateAndParseData()` and `WebToPay_CallbackValidator::validateAndParseData()` can return refunds. Check `status` before fulfilling an order. Only status 1 confirms payment. Replace the status-1-only `checkResponse()` with `validateAndParseData()` to process refunds. Record refunds separately, including partial refunds. If the first payment confirmation arrives after a refund, the demo keeps the order for manual review. It logs and groups identical refund notifications in the same second. Reconcile ambiguous cases against Paysera's records.

A 4.0.0 repeat request can restore an order created with 1.6. The callback keeps the original request version. The project setting ensures ss4 for these orders.

### Switch a project to ss4

1. **Prepare every integration that shares the project ID.** Stage an ss4 handler for every shop, worker, and refund endpoint before changing the setting or sending any live 4.0 request. Use the 4.0.0 line, the 1.10.0 line for the older API, or a compatible custom handler. Check the release is available before installing it.
   - Pass the whole query to `validateAndParseData()` unchanged. If you filter parameters, allow `data`, `ss4`, and `ss4_kid` for signed callbacks. Forward `data` alone for encrypted callbacks while `signedOnly` is off.
2. **Test Checkout Classic on production.** Check whether *Allow test payments* is already enabled. Turn it on if needed. Create a new order through the normal payment page redirect with `test=1` and send the callback to the prepared handler. Keep `useSandbox` off. The `test=1` request does not mark the project. Avoid `buildRepeatRequest()` during testing. It omits `test` and can mark the project even for a test order.
   - For signed callbacks, check that `data`, `ss4`, and `ss4_kid` arrive, that the ID appears in the production key list, and that `validateAndParseData()` succeeds. For encrypted callbacks with `signedOnly` off, verify decryption instead.
   - Match the order ID, amount, currency, and test flag against your records. Accept `test=1` only for an order created as a test. Never fulfil a live order from a test callback, even with status 1.
   - After testing, restore the previous *Allow test payments* setting. If you enabled it for this test, turn it off.
3. **Save *Used documentation version* as 4.0** in the Paysera project settings. If the option is unavailable, postpone the switch. This setting covers earlier payments, repeat requests, refunds, and retries that could otherwise lack `ss4`.
4. **Immediately activate all prepared handlers.** SMS callbacks and other callbacks without a request version can use the project version and lose legacy signatures as soon as you save the setting. Older handlers may refuse callbacks during the gap. Keep the gap shorter than the remaining retry window. Paysera normally retries payment and refund callbacks 15 minutes, 1 hour, 3 hours, and 1 day after creation. An older callback may already be on its last attempt.
5. **Verify delivery** on every integration. For live orders, omit `test` or set it to `0`. Confirm a Checkout payment only from a validated server callback with status 1. Signed return data at `accepturl` follows the same signature rules, but the buyer may never return and Paysera does not retry the redirect. If return data fails validation, show "Your payment is being processed" and wait for the server callback.

### Recover missed notifications

- **Checkout payment confirmation (status 1).** Check Paysera records for full or partial refunds before requesting a repeat in *Received payments*. A repeat can still report status 1 after a refund. Never fulfil an order on a late status 1 alone. Reconcile all refunds first and process each payment only once.
- **Payment report (status 4).** Reconcile the report against the recipient account using the order and request IDs. The report does not confirm receipt. A status 1 callback may never follow.
- **Refund (status 5).** Verify the signature as for a payment, or decrypt the callback if `signedOnly` is off. Record each refund separately using the `refund_*` fields. If a refund notification is missing, reconcile the refund against Paysera's records. Repeating a payment cannot recover a refund notification.
- **SMS.** Validate the SMS callback and match its `id` against your records. SMS callbacks have no payment `status`. Reconcile missed messages against Paysera records separately from *Received payments*.

Make processing safe to repeat and return HTTP 200 with the body `OK` after processing.

### What changes on a shared project

Library versions 4.0.0 and 1.10.0 send payment requests with protocol version 4.0.0. A live, signed `data` and `sign` request with version 4.0 or later can mark the whole project for ss4, even before you change the setting. Installing files alone does not set the mark. The automatic mark depends on the project's stored options and can be absent, so use the setting even if a new payment works.

While Paysera still sends legacy signatures, signed callbacks for requests from 1.6 include `ss1` and `ss2`, plus `ss3` from 1.9. Paysera can stop sending them for 4.0 callbacks on marked projects. A mark alone does not remove them from another shop's explicit 1.6 request. A separate rollout can remove them for the whole project, including older requests. Migrate before the planned legacy cutoff on 30 June 2027.

**Rollback.** Keep an ss4-capable handler if you revert the rest of the shop. Turn `signedOnly` off on every integration before you turn *Send data encrypted* on again. Once Paysera stops sending legacy signatures, 3.x and 1.8.1 cannot verify signed callbacks. Lowering the setting alone does not restore them. Paysera support can disable automatic marking, but that does not undo a 4.0 request or a wider rollout. Restore a working ss4 handler, verify delivery, and [recover missed notifications](#recover-missed-notifications) by type.

### Keys and errors

Use the [production key list](https://www.paysera.com/download/callback-signing-keys.json) for both test and live Checkout Classic payments. Paysera rebuilds and signs each signed callback on retry with the sender's current key. During rotation, the next public key is listed before use and the previous one stays listed during the transition.

Use `$factory->validateAndParseData($_GET)` or `WebToPay::validateAndParseData()` to check the callback fields before loading keys. With `signedOnly` the library downloads the list when it checks a signature, and it refuses a callback without signature fields before that. Without `signedOnly`, `getCallbackValidator()` loads the list at once, and even encrypted callbacks require a usable list. A validator that you keep between calls downloads the list again after 5 minutes. With a [saved list](#using-a-saved-list) it retains the original list, so request a new validator for each callback. A malformed or duplicate key leaves other valid IDs usable. There is no fallback to `public.key`.

Catch `WebToPayException`. If validation or processing fails, do not return `OK`. In a private log, record the error class, code, and safe diagnostic message. For connection and configuration errors, include the message from `getPrevious()` when available. Keep the demo’s PHP error log private. Never log the exception as a string, stack traces, passwords, callback payloads, signatures, or raw SMS responses. Keep diagnostics out of public responses.

- Alert on `WebToPay_Exception_Configuration`. Check for a missing or invalid saved list, missing OpenSSL or JSON support, and a missing password. Below PHP 7.1, a callback without signature fields can also cause this error because decryption is unavailable.
- If callback validation raises `E_SERVICE`, check the key service. The client can retry a temporary key download failure once within its original time budget. If `smsAnswer()` raises `E_SERVICE`, check delivery before retrying. Never repeat an SMS answer automatically.
- `E_DECRYPTION` occurs only when `signedOnly` is off. For repeated errors, check the project password and whether the handler forwards the signature fields. Damaged data can also cause this error.
- Repeated `E_UNKNOWN_KEY_ID` errors can mean the list is stale. Check the published list for the correct environment. For saved lists, the message includes the file age when available. Never trust a key supplied by a caller.
- Alert on `E_MISSING_SIGNATURE`. The callback lacks `ss4` or `ss4_kid`. Check the project version and parameter filters. With `signedOnly` on, also check that *Send data encrypted* is off. If all signature fields are missing or empty and `signedOnly` is off, the library tries decryption instead.

### Separately configured sandbox

Checkout Classic does not support `sandbox.paysera.com` for merchant testing. Use `test=1` on production as described above.

Only use the following configuration if you have separate sandbox access. Use sandbox credentials and the [sandbox key list](https://sandbox.paysera.com/download/callback-signing-keys.json) for that environment. Static calls use production by default. Select the sandbox on the factory for both the payment request and the callback.

```php
$factory = new WebToPay_Factory(array('projectId' => $projectId, 'password' => $password));
$factory->useSandbox(true);
$paymentUrl = $factory->getRequestBuilder()->buildRequestUrlFromData($payment);
```

In the callback endpoint, create the same sandbox factory and call
`$factory->validateAndParseData($_GET)`. If you override routes for a mock, set `callbackSigningKeys` too. Otherwise the factory uses Paysera's list for the selected environment. Key downloads require HTTPS. The static methods never use the sandbox file.

### Publishing signing keys

Publish a JSON object with a `keys` array. Each entry has three string fields.

- `kid` is a unique ID of 1 to 64 ASCII letters, digits, dots, underscores, or hyphens. Repeating an ID disables it, even if the entries are identical.
- `alg` is `RS256`, `RS384`, or `RS512` for RSA keys of at least 3072 bits, `ES256` for `prime256v1` or `ES384` for `secp384r1`.
- `public_key` is a PEM public key starting with `-----BEGIN PUBLIC KEY-----`.

Alert on duplicate IDs. Before switching senders, use the library to verify a callback signed with the new key against the published list.

### Signature format

`ss4` is the output of OpenSSL `openssl_sign` over the `data` field, in standard base64 with `+` replaced by `-`,
`/` by `_` and the `=` padding kept: PKCS#1 v1.5 for RS256/RS384/RS512, DER-encoded ECDSA for ES256/ES384.
Every algorithm is checked on PHP 5.4.8 and later; ES256 and ES384 also need PHP built with OpenSSL 1.0.0 or later.
PHP 5.4.0 to 5.4.7 cannot verify SHA-2 signatures.

Keys are fetched only over https, with the server certificate and host name verified. A key URL with `http://` is refused.
Below PHP 5.6 the library uses the curl extension when it is loaded, because PHP's own streams there check only
the certificate's common name. Without curl it uses streams with the common name check.
The library tries another CA bundle only after a certificate or CA failure.

1. The `caFile` factory option adds a trusted bundle for key downloads only, for example `'/path/ca.pem'`. Payment method and SMS requests use the PHP stream settings.
2. PHP 5.6 and later and curl can use the default trust store.
3. PHP 5.6 and later can use the file specified by `openssl.cafile`.
4. The library also checks common system bundles in `/etc/ssl` and `/etc/pki`.

### Reusing the downloaded list

To reuse the key list between callbacks, set `keyCacheDirectory` in the `WebToPay_Factory` configuration. By default the library saves nothing.

```php
$factory = new WebToPay_Factory(array(
    'projectId' => $projectId,
    'password' => $password,
    'keyCacheDirectory' => '/srv/shop/var/paysera-keys',
));
```

- Create the directory outside the web root. Only the user that runs your shop may have write access. Never use a shared temporary directory such as `/tmp`.
- The library uses a saved key list for at most 5 minutes, then downloads it again. A withdrawn key can therefore stay valid for up to 5 minutes.
- An unknown key ID makes the library download the list again early. It starts at most one download every 30 seconds. It can refuse callbacks while a download is still running, and for up to 30 seconds after a failed one. Paysera sends them again later.
- If the library cannot write to the directory or lock a file there, it raises `WebToPay_Exception_Configuration`.
- A [saved list](#using-a-saved-list) takes precedence over this directory.

### Using a saved list

If you want to control when the list changes, schedule your own refresh of a saved list. Refresh regularly, for example every hour, and after each rotation notice. Alert on refresh failures. If the host cannot download the list over verified HTTPS, use another trusted computer. Wait for Paysera to publish the first key.

Download the correct list over verified HTTPS to a temporary file in the same directory as the saved list. Verify that the list contains the current key and any announced replacement. Rename the temporary file over the saved list. Never deploy a test list to production.

Save `callback-signing-keys.json` next to the file you include (in `src` for `src/includes.php`). Use `callback-signing-keys-sandbox.json` for the sandbox. Verify that the file reaches the server. If an older Git ignore rule hides it, you may need `git add -f` for the public list.

With Composer, keep files outside `vendor`. Set `callbackSigningKeysFile` for production and `sandboxCallbackSigningKeysFile` for the sandbox. If you configure a path, supply a separate file for each environment you use. A missing, shared, or invalid configured file raises `WebToPay_Exception_Configuration`. Refresh the file before a rotation and remove withdrawn keys promptly. The library cannot update the saved list for you. A saved list takes precedence even when a key ID is unknown. To resume downloads, remove the default file or clear the configured paths and remove any default file.

The options `caFile`, `keyCacheDirectory`, `callbackSigningKeysFile`, and `sandboxCallbackSigningKeysFile` work only with a `WebToPay_Factory` that you create.
The static calls, such as `WebToPay::validateAndParseData` and `WebToPay::checkResponse`, cannot name another file:
they use the saved file next to WebToPay.php when it exists, and download the key list otherwise.

Static calls create a factory for each callback.
