#!/bin/sh
set -eu
if [ ! -f .env ]; then
  umask 077
  for key in DB_PASS SITE_PASS HASH_SALT; do
    printf '%s=%s\n' "$key" "$(openssl rand -hex 28)"
  done >.env
fi
docker compose up -d --wait
docker compose exec -T db psql -U slots -d slots -v ON_ERROR_STOP=1 -c 'CREATE EXTENSION IF NOT EXISTS pg_trgm; CREATE EXTENSION IF NOT EXISTS btree_gist;'
docker compose exec -T web php /private/install.php
docker compose exec -T web php /private/seed.php
