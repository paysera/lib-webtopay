set -e
if [ "${1:-}" = "--check" ]; then
    exec php check-bundle.php
fi
cd build
php phing-latest.phar
php ../check-bundle.php
php -r 'require "../WebToPay.php"; new WebToPay_Factory();'
