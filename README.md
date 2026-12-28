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
// to install the latest version
composer require webtopay/libwebtopay

// to install the old 1.x version (security fixes go into the latest 3.x release)
composer require webtopay/libwebtopay "^1.6"

// to install the old 2.x version with the new interface (security fixes go into the latest 3.x release)
composer require webtopay/libwebtopay "^2.0"

// to install version that can accept only callbacks signed by Paysera
composer require webtopay/libwebtopay "^3.2"
```

And then:
```php
<?php

require_once __DIR__ . '/vendor/autoload.php';
```

Pay attention that the ^3.0 version has the same interface as the ^2.0 but newest one is brought up to 
PHP 7.4 standards  and code style like `strict_types`, type hints etc

See [SECURITY.md](SECURITY.md) for the versions that get security fixes and for how to report a vulnerability.

Accept only callbacks signed by Paysera
=======================================

Anyone who knows the project password can create an encrypted callback. With this option the library accepts only callbacks that Paysera signed with its private key (`ss2` or `ss3`). It is off by default. It needs version 3.2.0 or later and the OpenSSL extension.

*Send data encrypted* belongs to the project, so changing it affects every shop, worker, and refund endpoint on the project ID. Switch in this order:

1. Make sure that every handler passes `data` and the received `ss2` and `ss3` to the library. Passing the whole query is the easiest way.
2. Turn off *Send data encrypted* in the Paysera project settings. Paysera builds every delivery attempt, retries included, with the project's current encryption setting.
3. Verify a signed callback on every integration. If you queue callbacks, first process the encrypted ones that are still in the queue. The option refuses them on every retry.
4. Turn the option on in every place that handles callbacks or `accepturl` return data. The examples use `$_GET`. If the project sends callbacks by POST, pass `$_POST` instead:

```php
$data = WebToPay::validateAndParseData($_GET, $projectId, $password, true);
```

```php
$factory = new WebToPay_Factory([
    WebToPay_Config::PARAM_PROJECT_ID => $projectId,
    WebToPay_Config::PARAM_PASSWORD => $password,
    WebToPay_Config::PARAM_SIGNED_ONLY => true,
]);
$data = $factory->getCallbackValidator()->validateAndParseData($_GET);
```

To go back, first turn the option off on every integration. Then you can turn *Send data encrypted* on again.

- **Refused callbacks.** The library refuses a callback without `ss2` or `ss3` with `WebToPay_Exception_Callback` and code `WebToPayException::E_MISSING_SIGNATURE`. If *Send data encrypted* is still on, no payment is confirmed in your shop.
- **Older versions ignore the option without an error.** Versions before 3.2.0 ignore the fourth argument and the `signedOnly` key. An older `WebToPay.php` loaded by another plugin does the same. Use the constant `WebToPay_Config::PARAM_SIGNED_ONLY`: it fails on an older version. With the static method, check `defined('WebToPay_Config::PARAM_SIGNED_ONLY')` first.
- **Plan the move to 4.0.** Paysera plans to stop sending `ss2` and `ss3` by 30 June 2027, possibly earlier. After that, 3.x cannot verify signed callbacks. Move to 4.0.0 once it is released.
- **Use a literal boolean.** The factory refuses any other type. Convert text settings yourself: PHP can turn `'false'` into `true` and `''` into `false` before the library sees the value.
- **Keep callback URLs private.** Signed data is not confidential. `data` is only base64-encoded, so anyone who can read the query string can read the payment and buyer fields. Keep the query strings of the callback and `accepturl` endpoints out of access logs.
- **Key download.** The library refuses an unsigned callback before it downloads the public key.
- **Custom code.** With the option on, the validator ignores `ss1` and refuses `WebToPay_Sign_SS1SignChecker`. If you supply your own checker, it must verify Paysera's public key signature. A factory subclass that overrides `getCallbackValidator()` and a validator subclass with its own constructor must pass `isSignedOnly()` on. A `WebToPay_Config` subclass that overrides `initConfig()` must call the parent method. A `WebToPay` subclass that overrides `validateAndParseData()` must add the parameter `bool $signedOnly = false` and pass it to the parent. Without the parameter, PHP 8 stops with a fatal error when it loads the class, even with the option off. If custom code does not pass the option on, encrypted callbacks are still accepted.

Keep the public key between callbacks
=====================================

To reuse the public key between callbacks, set `keyCacheDirectory` in the `WebToPay_Factory` configuration or the `KEY_CACHE_DIRECTORY` environment variable. By default the library saves nothing.

```php
$factory = new WebToPay_Factory(['projectId' => $projectId, 'password' => $password, 'keyCacheDirectory' => '/srv/shop/var/paysera-keys']);
```

- Create the directory outside the web root. Only the user that runs your shop may have write access. Never use a shared temporary directory such as `/tmp`.
- The library uses a saved public key for at most 5 minutes, then downloads it again. A withdrawn key can therefore stay valid for up to 5 minutes.
- A signature that does not match the saved key makes the library download the key again early. It starts at most one download every 30 seconds. It can refuse callbacks while a download is still running, and for up to 30 seconds after a failed one. Paysera sends them again later.
- Without this directory, a validator that you keep between calls downloads the key again after 5 minutes.
- If the library cannot write to the directory or lock a file there, it raises `WebToPay_Exception_Configuration`.

Testing
=======

    $ bash run_tests.sh
