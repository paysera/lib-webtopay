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

Security fixes go into the latest 3.x release. If you use 1.x or 2.x, move to 3.x to get them.

If you copied `WebToPay.php` or the `src` folder into your project by hand, no package manager updates that copy.
Replace it with the files of the latest release. `WebToPay::VERSION` shows which version you have.

If you can, check whether the latest release has the problem too. Report it in any case, and do not wait until you have
updated.
