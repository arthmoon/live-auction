#!/bin/sh
# A missing vendor/ makes RoadRunner fail in the least helpful way available:
# the worker cannot load autoload_runtime.php, dies, is restarted, dies again,
# and the only symptom is a container that never turns healthy. Minutes later
# something times out, saying nothing about the cause.
#
# So guard the server — and only the server. `composer install` is how vendor/
# comes into existence, and every other command (phpstan, phpunit, console) has
# its own, clearer failure when dependencies are missing.
set -e

if [ "$1" = "rr" ] && [ ! -f /app/vendor/autoload_runtime.php ]; then
    echo "vendor/ is missing or incomplete, so RoadRunner has nothing to serve." >&2
    echo "Dependencies are not baked into the dev image — the sources are mounted." >&2
    echo "Run 'make init' (first time) or 'make composer c=install'." >&2
    exit 1
fi

exec "$@"
