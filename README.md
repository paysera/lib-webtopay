lib-webtopay
========

The Checkout API (Payment Gateway API) allows for the collection of online payments with many payment methods. 
The Checkout API is easy to integrate – simply use one of our methods and the checkout processes will be performed 
automatically. The library can be used to check all the necessary security parameters of transferred and received data.
More information can be found in [the documentation](https://developers.paysera.com/en/checkout/basic).

Installation
============

> **Breaking changes – read before you update.** The single file and Composer 4.x require ss4 for signed callbacks.
> Prepare every handler on the project before the first live 4.0 request. Save *Used documentation version* as 4.0 before activating the upgrade.
> By default the library refuses encrypted callbacks. If *Send data encrypted* is on, follow [Accept only signed callbacks](#accept-only-signed-callbacks) before you update.
> Follow [Callback signatures](#callback-signatures) first.

Easiest way to use library is to include merged all-in-one file.
It is located in base libwebtopay directory, "WebToPay.php".
In this case you only need this one file.
Example:
```php
<?php

require_once('WebToPay.php');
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
composer require webtopay/libwebtopay:"^4.0"
```

Version 4.0.0 requires PHP 7.4 or later with OpenSSL and JSON. For the older API on PHP 5.4.8 or later, use the 1.10.0 line when available.

## Testing

    $ bash run_tests.sh

Callback signatures
-------------------

For a signed callback the library checks only `ss4` against the key identified by `ss4_kid`. It refuses a signed callback without a valid `ss4`. Encrypted callbacks carry no signature fields and depend on the project password alone. Keep it secret. Paysera encrypts callbacks only if the project uses encryption.

By default the library accepts only callbacks signed by Paysera and refuses encrypted ones. See [Accept only signed callbacks](#accept-only-signed-callbacks). The instructions for encrypted callbacks below apply only when `signedOnly` is off.

For encrypted callbacks, omit the signature fields. The library treats `null` and `''` as absent. Any nonempty value in `ss1`, `ss2`, `ss3`, `ss4`, or `ss4_kid` requires signature verification. A signed callback still needs both `ss4` and `ss4_kid`.

### Accept only signed callbacks

The `signedOnly` option is on by default. The library then refuses a callback without `ss4` and `ss4_kid` with code `E_MISSING_SIGNATURE`. To accept encrypted callbacks too, pass `false` as the fourth argument of `WebToPay::validateAndParseData()` or set `WebToPay_Config::PARAM_SIGNED_ONLY => false` in the `WebToPay_Factory` configuration.

- **Set it everywhere.** Set the option on every call and every factory that handles callbacks or `accepturl` return data, refund workers included. It is not a project-wide setting. If you queue callbacks, first process the encrypted ones that are still in the queue. The option refuses them on every retry.
- **Use a literal boolean.** The factory refuses any other type. Convert text settings yourself: PHP can turn `'false'` into `true` and `''` into `false` before the library sees the value.
- **Older copies ignore the option.** If another plugin loads an older `WebToPay.php` first, that version accepts encrypted callbacks and ignores the option without an error. Version 3.2.0 knows the option but leaves it off by default. Check `defined('WebToPay_Config::PARAM_SIGNED_ONLY')` and pass `true` explicitly.
- **Keep callback URLs private.** Signed data is not confidential. `data` is only base64-encoded, so anyone who can read the query string can read the payment and buyer fields. Keep the query strings of the callback and `accepturl` endpoints out of access logs.
- **Custom code.** With the option on, the validator requires `ss4` and `ss4_kid`, ignores `ss1`, and refuses `WebToPay_Sign_SS1SignChecker`. If you supply your own checker, it must verify Paysera's public key signature. A factory subclass that overrides `getCallbackValidator()` must pass `isSignedOnly()` to the validator. A `WebToPay` subclass that overrides `validateAndParseData()` must add the parameter `bool $signedOnly = true` and pass it to the parent. Without the parameter, PHP 8 stops with a fatal error when it loads the class.

*Send data encrypted* belongs to the project, so changing it affects every shop, worker, and refund endpoint on the project ID. If it is on, switch in this order:

1. Install 4.0 with `signedOnly` off on every integration of the project. It then accepts both signed and encrypted callbacks.
2. Complete [Switch a project to ss4](#switch-a-project-to-ss4), including *Used documentation version* 4.0.
3. Turn off *Send data encrypted*. Paysera builds every delivery attempt, retries included, with the project's current encryption setting.
4. Verify a signed callback on every integration.
5. Remove the `false` on every integration.

To go back, first turn `signedOnly` off on every integration. Then you can turn *Send data encrypted* on again or return to an older library. Except for the 1.10.0 line, older versions cannot verify `ss4`. See also [Rollback](#what-changes-on-a-shared-project).

### Switch a project to ss4

1. **Prepare every integration that shares the project ID.** Stage an ss4 handler for every shop, worker, and refund endpoint before changing the setting or sending any live 4.0 request. Use the 4.0.0 line, the 1.10.0 line for the older API, or a compatible custom handler. The 1.10.0 line accepts encrypted callbacks by default. If *Send data encrypted* is on, turn `signedOnly` off in every 4.0 handler first. Check the release is available before installing it.
   - Pass the whole query to `validateAndParseData()` unchanged. If you filter parameters, allow `data`, `ss4`, and `ss4_kid` for signed callbacks. If `signedOnly` is off, forward `data` alone for encrypted callbacks.
2. **Test Checkout Classic on production.** Check whether *Allow test payments* is already enabled. Turn it on if needed. Create a new order through the normal payment page redirect with `test=1` and send the callback to the prepared handler. Keep `useSandbox` off. The `test=1` request does not mark the project. Avoid `buildRepeatRequest()` during testing. It omits `test` and can mark the project even for a test order.
   - For signed callbacks, check that `data`, `ss4`, and `ss4_kid` arrive, that the ID appears in the production key list, and that `validateAndParseData()` succeeds. For encrypted callbacks with `signedOnly` off, verify decryption instead.
   - Match the order ID, amount, currency, and test flag against your records. Accept `test=1` only for an order created as a test. Never fulfil a live order from a test callback, even with status 1.
   - After testing, restore the previous *Allow test payments* setting. If you enabled it for this test, turn it off.
3. **Save *Used documentation version* as 4.0** in the Paysera project settings. If the option is unavailable, postpone the switch. This setting covers earlier payments, repeat requests, refunds, and retries that could otherwise lack `ss4`.
4. **Immediately activate all prepared handlers.** SMS callbacks and other callbacks without a request version can use the project version and lose legacy signatures as soon as you save the setting. Older handlers may refuse callbacks during the gap. Keep the gap shorter than the remaining retry window. Paysera normally retries payment and refund callbacks 15 minutes, 1 hour, 3 hours, and 1 day after creation. An older callback may already be on its last attempt.
5. **Verify delivery** on every integration. For live orders, omit `test` or set it to `0`. Confirm a Checkout payment only from a validated server callback with status 1. Signed return data at `accepturl` follows the same signature rules, but the buyer may never return and Paysera does not retry the redirect. If return data fails validation, show "Your payment is being processed" and wait for the server callback.

### Recover missed notifications

- **Checkout payment confirmation (status 1).** Check Paysera records for full or partial refunds before requesting a repeat in *Received payments*. A repeat can still report status 1 after a refund. Never fulfil an order on a late status 1 alone. Reconcile all refunds first and process each payment only once. A payment report with status 4 does not confirm payment.
- **Refund (status 5).** Verify the signature as for a payment, or decrypt the callback if `signedOnly` is off. Record each refund separately using the `refund_*` fields. If a refund notification is missing, reconcile the refund against Paysera's records. Repeating a payment cannot recover a refund notification.
- **SMS.** Validate the SMS callback and match its `id` against your records. SMS callbacks have no payment `status`. Reconcile missed messages against Paysera records separately from *Received payments*.

Make processing safe to repeat and return HTTP 200 with the body `OK` after processing.

### What changes on a shared project

Library versions 4.0.0 and 1.10.0 send payment requests with protocol version 4.0.0. A live, signed `data` and `sign` request with version 4.0 or later can mark the whole project for ss4, even before you change the setting. Installing files alone does not set the mark. The automatic mark depends on the project's stored options and can be absent, so use the setting even if a new payment works.

While Paysera still sends legacy signatures, signed callbacks for requests from 1.6 include `ss1` and `ss2`, plus `ss3` from 1.9. Paysera can stop sending them for 4.0 callbacks on marked projects. A mark alone does not remove them from another shop's explicit 1.6 request. A separate rollout can remove them for the whole project, including older requests. Migrate before the planned legacy cutoff on 30 June 2027.

**Rollback.** Keep an ss4-capable handler if you revert the rest of the shop. Turn `signedOnly` off on every integration before you turn *Send data encrypted* on again. Once Paysera stops sending legacy signatures, 3.x and 1.8.1 cannot verify signed callbacks. Lowering the setting alone does not restore them. Paysera support can disable automatic marking, but that does not undo a 4.0 request or a wider rollout. Restore a working ss4 handler, verify delivery, and [recover missed notifications](#recover-missed-notifications) by type.

### Keys and errors

Use the [production key list](https://www.paysera.com/download/callback-signing-keys.json) for both test and live Checkout Classic payments. Paysera rebuilds and signs each signed callback on retry with the sender's current key. During rotation, the next public key is listed before use and the previous one stays listed during the transition.

The library loads the list when it checks a signature. It refuses a callback without signature fields before it loads the list. If `signedOnly` is off, `getCallbackValidator()` loads the list at once, and an empty or unusable list stops validation even for an encrypted callback. A validator that you keep between calls downloads the list again after 5 minutes. A malformed or duplicate key cannot be used, but other valid key IDs still work. There is no fallback to `public.key`.

To reuse the key list between callbacks, set `keyCacheDirectory` in the `WebToPay_Factory` configuration or the `KEY_CACHE_DIRECTORY` environment variable. By default the library saves nothing.

```php
$factory = new WebToPay_Factory(['projectId' => $projectId, 'password' => $password, 'keyCacheDirectory' => '/srv/shop/var/paysera-keys']);
```

- Create the directory outside the web root. Only the user that runs your shop may have write access. Never use a shared temporary directory such as `/tmp`.
- The library uses a saved key list for at most 5 minutes, then downloads it again. A withdrawn key can therefore stay valid for up to 5 minutes.
- An unknown key ID makes the library download the list again early. It starts at most one download every 30 seconds. It can refuse callbacks while a download is still running, and for up to 30 seconds after a failed one. Paysera sends them again later.
- If the library cannot write to the directory or lock a file there, it raises `WebToPay_Exception_Configuration`.

Catch `WebToPayException`. If validation or processing fails, do not return `OK`. Log the error class and code privately. Keep passwords, callback data, signatures, full exception text, and stack traces out of logs and public responses.

- Alert on `E_SERVICE`. Check the key service and retry when it recovers.
- `E_DECRYPTION` occurs only when `signedOnly` is off. For repeated errors, check the project password and whether the handler forwards the signature fields. Damaged data can also cause this error.
- Repeated `E_UNKNOWN_KEY_ID` errors can mean the list is stale. Check the published list for the correct environment. Never trust a key supplied by a caller.
- Alert on `E_MISSING_SIGNATURE`. The callback lacks `ss4` or `ss4_kid`. Check that *Send data encrypted* is off, then check the project version and parameter filters. If all signature fields are missing and `signedOnly` is off, the library tries decryption instead.

### Separately configured sandbox

Checkout Classic does not support `sandbox.paysera.com` for merchant testing. Use `test=1` on production as described above.

Only use the following configuration if you have separate sandbox access. Use sandbox credentials and the [sandbox key list](https://sandbox.paysera.com/download/callback-signing-keys.json) for that environment. Static calls use production by default. Select the sandbox on the factory for both the payment request and the callback.

```php
$factory = new WebToPay_Factory(array('projectId' => $projectId, 'password' => $password));
$factory->useSandbox(true);
$paymentUrl = $factory->getRequestBuilder()->buildRequestUrlFromData($payment);
```

In the callback endpoint, create the same sandbox factory and call
`$factory->getCallbackValidator()->validateAndParseData($_GET)`. If you override routes for a mock, set `callbackSigningKeys` too. Otherwise the factory uses Paysera's list for the selected environment. Key downloads require HTTPS. You can also override the list with `PRODUCTION_CALLBACK_SIGNING_KEYS` or `SANDBOX_CALLBACK_SIGNING_KEYS`.

### Publishing signing keys

Publish a JSON object with a `keys` array. Each entry has three string fields.

- `kid` is a unique ID of 1 to 64 ASCII letters, digits, dots, underscores, or hyphens. Repeating an ID disables it, even if the entries are identical.
- `alg` is `RS256`, `RS384`, or `RS512` for RSA keys of at least 3072 bits, `ES256` for `prime256v1` or `ES384` for `secp384r1`.
- `public_key` is a PEM public key starting with `-----BEGIN PUBLIC KEY-----`.

Alert on duplicate IDs. Before switching senders, use the library to verify a callback signed with the new key against the published list.

### Signature format

`ss4` is the output of OpenSSL `openssl_sign` over the `data` field, in standard base64 with `+` replaced by `-`, `/` by `_` and the `=` padding kept, so a decoder must accept padding: PKCS#1 v1.5 for RS256/RS384/RS512, DER-encoded ECDSA for ES256/ES384 (not the JOSE R||S form).
