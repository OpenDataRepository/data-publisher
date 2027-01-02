#!/bin/bash

# Runs the PHPUnit suite with the repository's root phpunit.xml.dist (see tests/README.md).
# With no arguments: the unit and functional suites.  Works in any git worktree.
#
# Usage examples:
#   ./run_phpunit_tests.sh
#   ./run_phpunit_tests.sh --testsuite unit
#   ./run_phpunit_tests.sh --testsuite functional
#   ./run_phpunit_tests.sh --testsuite e2e        (on request only)
#   ./run_phpunit_tests.sh --testsuite legacy     (on request only; old tests needing their own databases)

cd "$(dirname "$0")" || exit 1
exec php vendor/phpunit/phpunit/phpunit -c phpunit.xml.dist "$@"
