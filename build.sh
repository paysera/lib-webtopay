if [ "${1:-}" = "--check" ]; then
    exec php check-bundle.php
fi
cd build
php phing-latest.phar
