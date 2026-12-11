lib-webtopay
========

The Checkout API (Payment Gateway API) allows for the collection of online payments with many payment methods. 
The Checkout API is easy to integrate – simply use one of our methods and the checkout processes will be performed 
automatically. The library can be used to check all the necessary security parameters of transferred and received data.
More information can be found in [the documentation](https://developers.paysera.com/en/checkout/basic).

Installation
============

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
Another way to install library is using composer:
```
"composer require webtopay/libwebtopay "^1.6"
```

Testing
=======

    $ phpunit

Demo
===============

demo_shop is a simple example how you can integrate library to your project.
It also shows how to get payment methods available for your project and specific amount.

Demo needs write permissions to folder /var to function properly.
If you want to test demo online, also change parameters in includes/config.php file to your project's.
If you are testing offline, demos will still work, but paysera.com will be unable to send callback to your site - 
you can login to your account and copy-and-paste the callback link in your browser in that case.

Callback signatures
-------------------

Version 1.10.0 keeps the 1.6 calls and runs on PHP 5.4.8 and later. It needs the OpenSSL and JSON extensions.
It checks the `ss4` signature of a callback once Paysera publishes a key at
https://www.paysera.com/download/callback-signing-keys.json
(sandbox: https://sandbox.paysera.com/download/callback-signing-keys.json).
Then a signed callback without a valid `ss4` is refused, and `ss1` and `ss2` are not checked.
While the list is empty, `ss2` is checked with https://www.paysera.com/download/public.key as before.
A key list that cannot be read is an error; the library never falls back to the old signatures then.
An encrypted callback carries no signature: it is still decrypted with the project password, as in 4.0.0,
and refused when no project password is configured. Decrypting it needs PHP 7.1 or later;
on older PHP versions an encrypted callback is refused.
The library reads the key list before it looks at any callback, an encrypted one included.
If the list cannot be read, the callback is refused. If the list is empty, the library downloads
https://www.paysera.com/download/public.key instead, and the callback is refused if that download fails.

Payment requests from this version carry version 4.0.0, so Paysera adds `ss4` to their callbacks.
Paysera treats them like requests from version 1.9 and later in two more ways.
Callbacks also carry `ss3`, `request_amount`, `request_currency`, `pay_amount` and `pay_currency`.
When a payment is refunded, Paysera sends a callback with status 5 and the `refund_*` fields, so check `status` before you mark an order as paid.
Encryption does not depend on the version: Paysera encrypts callbacks only when encryption is switched on in the project settings.
`WebToPay::VERSION` is this protocol version, as in every 1.x release, so your logs show v4.0.0.
Before you deploy 1.10.0, set *Used documentation version* to 4.0 in your Paysera project settings. This step is required.
With this setting, Paysera adds `ss4` to every signed callback of the project.
Once Paysera publishes a key, a callback without `ss4` is refused.
Without the setting, a callback of a payment made before the upgrade or of a refund can come without `ss4` and is refused.
Paysera retries a refused callback 1 hour, 3 hours and 1 day after the callback was created.
A callback that is still refused after its last retry stays refused until you repeat it
from the list of received payments in Paysera.

`ss4` is the output of OpenSSL `openssl_sign` over the `data` field, in standard base64 with `+` replaced by `-`,
`/` by `_` and the `=` padding kept: PKCS#1 v1.5 for RS256/RS384/RS512, DER-encoded ECDSA for ES256/ES384.
Every algorithm is checked on PHP 5.4.8 and later; ES256 and ES384 also need PHP built with OpenSSL 1.0.0 or later.
PHP 5.4.0 to 5.4.7 cannot verify SHA-2 signatures.

Keys are fetched only over https, with the server certificate and host name verified. A key URL with `http://` is refused.
Below PHP 5.6 the library uses the curl extension when it is loaded, because PHP's own streams there check only
the certificate's common name. Without curl it uses streams with the common name check.
The library tries these CA bundles in turn until one connection succeeds:

1. the file named by the factory option `caFile`, for example `new WebToPay_Factory(array('projectId' => ..., 'caFile' => '/path/ca.pem'))`.
   It adds a trusted bundle and does not pin it: the bundles below are still tried;
2. on PHP 5.6 and later, and with curl, the default store of OpenSSL or curl;
3. the file named by `openssl.cafile`;
4. /etc/ssl/certs/ca-certificates.crt, /etc/pki/tls/certs/ca-bundle.crt and /etc/ssl/cert.pem, where they exist.

If your server cannot reach www.paysera.com over https, save the key list once:
download https://www.paysera.com/download/callback-signing-keys.json on another computer and put it next to the
WebToPay.php file you include, as `callback-signing-keys.json` (sandbox: `callback-signing-keys-sandbox.json`).
With `src/includes.php` the place is the `src` folder. Composer replaces its `vendor` folder on install and update,
so with Composer create a `WebToPay_Factory` and name the file with its option instead. A factory can name another local file:
`new WebToPay_Factory(array('projectId' => ..., 'callbackSigningKeysFile' => '/path/keys.json'))`.
The saved file is used instead of the download and must hold at least one key. Never deploy a key list made for tests.
When Paysera announces a new key, save the list again before Paysera starts signing with it:
a callback signed by a key that is not in your file is refused.

The options `caFile` and `callbackSigningKeysFile` work only with a `WebToPay_Factory` that you create.
The static calls, such as `WebToPay::validateAndParseData` and `WebToPay::checkResponse`, cannot name another file:
they use the saved file next to WebToPay.php when it exists, and download the key list otherwise.

A factory downloads the key list once and keeps it for its own lifetime.
The static calls build a new factory for every callback, so they always read the current list.
