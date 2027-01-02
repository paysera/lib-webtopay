# Security policy

## Report a vulnerability

Do not open a public issue or pull request for a security problem. Report it in one of these ways:

- Open a [private report on GitHub](https://github.com/paysera/lib-webtopay/security/advisories/new).
- Send an email to **security@paysera.com**.

Include the library version, the PHP version, what you observed and how to reproduce it. Do not include real project
passwords or personal data.

## Scope

This policy covers the code in this repository. Report vulnerabilities in Paysera websites, apps, and APIs to
**security@paysera.com** too.

## Supported versions

Security fixes go into the latest stable release. Until 4.0.0 is available, this is the latest 3.x release.
Version 3.x cannot verify `ss4`. If your project already uses `ss4`, keep an ss4 callback handler in place.

For `ss4` support, use 4.0.0 or later on PHP 7.4 or later. For the older API on PHP 5.4.8 or later,
use 1.10.0 when available. Follow the [callback migration steps](README.md#switch-a-project-to-ss4)
before you update.

If you copied `WebToPay.php` or the `src` folder into your project by hand, no package manager updates that copy.
Replace it with the files from the release you choose.
In 4.0.0, `WebToPay::VERSION` identifies the library version. In 1.10.0, use `WebToPay::LIBRARY_VERSION`.
In that release, `WebToPay::VERSION` identifies the request protocol (4.0.0).

If you can, check whether the latest release has the problem too. Report it in any case, and do not wait until you have
updated.
