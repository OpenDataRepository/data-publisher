# ODR automated tests

PHPUnit 11. Everything is configured by `phpunit.xml.dist` in the repository root.

## Running

`bin/phpunit` exists only where composer made it, so use the vendored PHPUnit; this works in any git worktree:

    php vendor/phpunit/phpunit/phpunit                        # unit + functional (the default)
    php vendor/phpunit/phpunit/phpunit --testsuite unit       # no database, a fraction of a second
    php vendor/phpunit/phpunit/phpunit --testsuite functional # boots the kernel, reads the dev database
    php vendor/phpunit/phpunit/phpunit --testsuite e2e        # only when asked for
    php vendor/phpunit/phpunit/phpunit --testsuite legacy     # only when asked for
    ./run_phpunit_tests.sh [phpunit options]                  # the same, from any folder

`e2e` and `legacy` are left out of a bare run (`defaultTestSuite`). Select them with `--testsuite`;
`--group legacy` on its own selects nothing, because the default suites are unit + functional. A path argument
(`phpunit tests/Unit/SmokeTest.php`) bypasses the default suites and runs that file.

| Suite | Folder | What |
|---|---|---|
| unit | `tests/Unit` | pure PHP, no kernel, no database |
| functional | `tests/Functional` | in-process requests through `TestKernel` |
| e2e | `tests/E2E` | real HTTP against the RRUFF WordPress dev site |
| legacy | old files under `src/**/Tests` | the pre-PHPUnit-11 tests; need their own databases |

## One-time setup: the private config

Create `~/.config/odr-tests/odr-tests.ini` (mode **0600**, the suite refuses anything looser) from the template
`tests/odr-tests.ini.dist`. Each value can also come from `ODR_TEST_<SECTION>_<KEY>` in the environment, and
`ODR_TEST_CONFIG` names another file.

    [db]
    parameters = /absolute/path/to/parameters.yml     # the database login to use (path only)
    allowed_databases = name_of_the_dev_database      # the suite refuses any other

The parameters file is imported **by path** into the generated test configuration; the suite never copies or prints
it. (Symfony's compiled container in `var/cache/test` does contain the parameter values, as any Symfony cache does;
that folder is git-ignored and mode 0700.)

## How the tests are isolated

* `tests/bootstrap.php` points the autoloader at THIS checkout's `src/` (in a git worktree `vendor/` is a symlink to
  the main checkout, which would otherwise supply the code).
* `TestKernel` refuses to boot if `ODR_APP_DIR` is set. It renders its configuration into `var/test/config/` from the
  committed `.dist` files, so the tests check what is committed. Cache is `var/cache/test`, log `var/log/test.log`.
* Redis/cache prefix is `odrtest_<user>_<hash of the checkout path>`. After a run the extension deletes only keys with
  that prefix (SCAN + UNLINK). **Never run `redis-cli flushall/flushdb/keys`: Redis holds every dev site's cache.**
* JWT keys for the tests are generated once in `var/test/jwt`; the dev keys are never used. Mail is `null://null`.
  The job queue (`pheanstalk`) is `FakePheanstalk`, which records jobs and never connects.
* Web, upload, tmp and crypto folders are under `var/test/` (`odr_web_directory` is `var/test/web`, never the live
  `web/`). The external base URLs (site, WordPress, elastic, jupyterhub) point at unreachable hosts.
* The cache also invalidates the dev site's own cache prefix (added to `related_memcached_key_prefixes` in the
  container), so a test that changes data does not leave the dev site with stale entries.
* Guards (`tests/Support/Guards.php`) stop the whole run (exit 2) if the database host is not localhost, the database is not in
  `allowed_databases`, a cache/log/tmp folder is outside the checkout or inside a live instance listed in
  `instances.list` (or the `web/`, `var/`, `app/` they resolve to), the Redis prefix does not start with `odrtest_`,
  or `mailer_dsn` is not `null://null`. The real Doctrine connection parameters are checked too.
* Failure messages should pass through `Redactor::mask()`; passwords and tokens are held in `Secret` objects, which
  hide themselves when printed. The dev database is a copy of production: never print real users' emails.
* Requests made with `OdrKernelBrowser` fill `$_POST` and `CONTENT_TYPE` (some controllers read them directly).
  `php://input` cannot be faked; endpoints that read it need real HTTP.

Generated files live under `var/test/` (git-ignored).

## The legacy suite

The old tests (`APIControllerTest*`, `SearchAPIService*`, `CSVImportHelperServiceTest`) were written for other
databases (`odr_theta_2`, eta.odr.io) and are due for porting and then deletion. `redis-cli flushall` in them now
clears only the test prefix. Run them only on request (`--testsuite legacy`), never against a database you care about.
`--testsuite legacy --list-tests` only lists them.

Settings the legacy tests read (private ini section `[legacy]`, or the environment variable in brackets):

* `APIControllerTest`, `APIControllerPublishTest`: `api_baseurl`, `api_username`, `api_password`
  (`ODR_TEST_LEGACY_API_BASEURL`, `_USERNAME`, `_PASSWORD`); plus `api_user_email` (`ODR_TEST_LEGACY_API_USER_EMAIL`)
  or `publish_user_email_1` to `_3` (`ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_1` to `_3`). They skip when unset.
* `APIControllerTest_alt` (from the deleted `app/phpunit_tests.xml.dist`): environment variables `BASEURL`,
  `API_BASEURL`, `API_TESTING_DB`, `API_USERNAME`, `API_USER_PASSWORD`. It needs the `odr_theta_2` database and a
  `phpunit_testing.dmp` in the checkout; its old database restore was removed.
* The template and service tests (`SearchAPIService_templateTest` versus the other `SearchAPIService*` and
  `CSVImportHelperServiceTest`) need different databases, which is why the old config had separate suites.
