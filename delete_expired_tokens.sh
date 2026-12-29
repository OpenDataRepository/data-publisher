#!/bin/bash
# Deletes expired API refresh tokens (gesdinet/jwt-refresh-token-bundle).  Safe to run from cron,
# e.g. daily.  (It used to clean FOSOAuthServerBundle tokens; that bundle is gone.)
cd "$(dirname "$0")" && php app/console gesdinet:jwt:clear --env=prod
