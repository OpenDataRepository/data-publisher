# ODR automated tests

PHPUnit 11. Everything is configured by `phpunit.xml.dist` in the repository root.

## Setup (once per clone)

    ./tests/setup.sh

Run it in the main clone (not in a git worktree: a worktree shares the main clone's git config). It

* sets `core.hooksPath` to `.githooks` for this repository only (never `--global`);
* creates `~/.config/odr-tests/` (mode 0700) and `odr-tests.ini` (mode 0600) from `tests/odr-tests.ini.dist`
  when missing (`ODR_TEST_CONFIG` names another file, as it does for the suite); then edit `[db] parameters` and `allowed_databases` (see "The private config" below);
* checks php, `vendor/`, flock, Redis (127.0.0.1:6379) and the database, and lists what is missing.

## Running

Use the runner; it raises the stack limit (large generated PHP files segfault with the default 8 MB) and takes a
lock so only one database-backed run happens at a time (`~/.cache/odr-tests/run.lock`; a second run says it is
waiting):

    ./tests/run.sh unit          # no database, seconds
    ./tests/run.sh functional    # boots the kernel, reads the dev database (about 2.5-4 minutes warm)
    ./tests/run.sh all           # unit, then functional
    ./tests/run.sh e2e           # RRUFF WordPress flows; on demand only, never in the hook
    ./tests/run.sh janitor       # remove leftover throwaway test data (once tests/bin/janitor.php exists)
    ./tests/run.sh unit --filter Foo      # extra arguments go to PHPUnit

`./run_phpunit_tests.sh` forwards to the same commands; any other arguments go straight to PHPUnit
(`./run_phpunit_tests.sh --testsuite legacy`). To call PHPUnit yourself (`bin/phpunit` exists only where composer
made it; this works in any git worktree):

    php vendor/phpunit/phpunit/phpunit --testsuite unit

`e2e` and `legacy` are left out of a bare PHPUnit run (`defaultTestSuite`). A path argument
(`phpunit tests/Unit/SmokeTest.php`) bypasses the default suites and runs that file.

| Suite | Folder | What |
|---|---|---|
| unit | `tests/Unit` | pure PHP, no kernel, no database |
| functional | `tests/Functional` | in-process requests through `TestKernel` |
| e2e | `tests/E2E` | real HTTP against the RRUFF WordPress dev site |
| legacy | old files under `src/**/Tests` | the pre-PHPUnit-11 tests; need their own databases |

## The pre-push hook

`./tests/setup.sh` enables `.githooks/pre-push`, which runs `./tests/run.sh prepush` on every `git push`:

* It tests the commit(s) being PUSHED (the tip of each pushed ref; branch deletions are skipped; it does not test
  the intermediate commits), not your working tree. The
  commit is checked out in a persistent detached worktree outside the repo
  (`~/.cache/odr-tests/prepush/<repo id>`, created on first use, with `vendor` linked and a warm cache), so
  uncommitted files neither hide nor cause failures.
* It runs unit, then functional, printing the time of each (about 3-5 minutes). Output appears in full only on a
  failure; the last run of each suite is in `~/.cache/odr-tests/last-<suite>.log`.
* A pass is remembered by git tree hash, PHP version and a fingerprint of `vendor/composer/installed.json`
  (`~/.cache/odr-tests/passed/`): pushing the same tree again skips the run. Runs with extra PHPUnit arguments
  (`ODR_PREPUSH_PHPUNIT_ARGS`) are never remembered; the hook fails a suite that runs no tests.
* Only one run at a time (`~/.cache/odr-tests/run.lock`, in every mode, including `ODR_PREPUSH=unit`). A second run
  waits up to 30 minutes (`ODR_TESTS_LOCK_TIMEOUT`, seconds), then fails and blocks the push.
* `git push --dry-run` also runs the suite.
* The e2e suite is not run. When the pushed range touches WordPress/login-related files (the `WP_PATHS` list at the
  top of `tests/run.sh`: `security.yml.dist`, `Component/Security/`, `WPAutoLoginSubscriber.php`,
  `setup_api_refresh_tokens.sh`, `UserBundle/`, `tests/E2E/`, `AppKernel.php`, `web/app.php`, the main `.yml.dist`
  configs, `GateMemberPassSubscriber.php`, `ODRUserController.php`, anything under a `wordpress` path) the hook prints
  a reminder to run `./tests/run.sh e2e`.
* If the database or Redis is unreachable the hook fails at once with one message (it does not skip silently).

### Bypasses

    git push --no-verify          # skip the hook entirely
    ODR_PREPUSH=skip git push     # skip with a banner; logged to ~/.cache/odr-tests/bypass.log
    ODR_PREPUSH=unit git push     # unit tests only (when the database or Redis is down)

Every message that blocks a push from the hook repeats these. `skip` and `unit` pushes are logged (time, user,
refs and shas) in `~/.cache/odr-tests/bypass.log`. To turn the hook off for a clone: `git config --unset core.hooksPath`.
Set `ODR_TESTS_CACHE` to move the state folder (`~/.cache/odr-tests`).

### Limits

* `core.hooksPath` is the relative path `.githooks`, so each worktree uses its OWN `.githooks/`. A worktree whose
  branch was created before the hook was committed (it has no `.githooks/`) runs no hook at all; merge or rebase
  onto main first. All worktrees share the one persistent test worktree and the one lock.
* `git --git-dir=... --work-tree=... push` run from outside the work tree runs no hook at all (the relative
  `core.hooksPath` resolves against the current folder). Run it from inside the checkout.
* The hook adds, prunes and locks worktree entries in the repository's `.git` (for its persistent test worktree under
  `~/.cache/odr-tests/prepush/`), but never touches your branches, index or files; it refuses to touch anything that is
  not a linked worktree of this repository.
* The pushing checkout needs a `vendor/` (or a link to one); the hook blocks with a message when it is missing.

## Fixtures and throwaway test data

(To be written with the fixtures work package.)

## The private config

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
