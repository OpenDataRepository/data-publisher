#!/bin/bash

# Compatibility wrapper: runs ./tests/run.sh (see tests/README.md).
#   ./run_phpunit_tests.sh                    unit + functional
#   ./run_phpunit_tests.sh unit|functional|all|e2e|prepush|janitor [phpunit options]
# Anything else is passed straight to PHPUnit (e.g. ./run_phpunit_tests.sh --testsuite legacy).

cd "$(dirname "$0")" || exit 1
case "${1:-}" in
    unit|functional|all|e2e|prepush|janitor) exec ./tests/run.sh "$@" ;;
    "") exec ./tests/run.sh all ;;
    *) exec php vendor/phpunit/phpunit/phpunit -c phpunit.xml.dist "$@" ;;
esac
