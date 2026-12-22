#!/usr/bin/env bash
# Brings the stack up in a Claude Code cloud session: Docker, an app image, vendor/, the
# secrets of .env.local, the key pair and the migrations. Docker Hub limits the session's
# address, and Alpine's CDN and GitHub's zipballs are closed to it, so images come through
# mirror.gcr.io, the app image is Ubuntu with PHP 8.5, and composer installs from git.
# Idempotent: run it again at any time.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
if [ "${CLAUDE_CODE_REMOTE:-}" != true ]; then
  echo "Only for a Claude Code cloud session: it rewrites .env.local and Docker's settings. Locally, start it as SKILL.md says." >&2
  exit 1
fi
WORK=$(mktemp -d)
CA=/root/.ccr/ca-bundle.crt
PROXY=${HTTPS_PROXY:-${https_proxy:-}}

mkdir -p /etc/docker
echo '{"registry-mirrors":["https://mirror.gcr.io"]}' > /etc/docker/daemon.json
if ! docker info >/dev/null 2>&1; then
  (dockerd > /var/log/dockerd.log 2>&1 &)
  for _ in $(seq 30); do docker info >/dev/null 2>&1 && break; sleep 1; done
fi

if ! docker image inspect workspace-app >/dev/null 2>&1; then
  cp "$CA" "$WORK/ca.crt"
  cat > "$WORK/Dockerfile" <<'DOCKERFILE'
FROM ubuntu:26.04
COPY ca.crt /usr/local/share/ca-certificates/proxy.crt
ARG https_proxy
RUN echo 'Acquire::https::CAInfo "/usr/local/share/ca-certificates/proxy.crt";' > /etc/apt/apt.conf.d/ca \
 && sed -i 's#http://#https://#g' /etc/apt/sources.list.d/*.sources \
 && apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends \
    ca-certificates git unzip curl bash make \
    php8.5-cli php8.5-fpm php8.5-pgsql php8.5-intl php8.5-zip php8.5-redis php8.5-amqp php8.5-xdebug \
    php8.5-mbstring php8.5-xml php8.5-curl php8.5-bcmath \
 && update-ca-certificates && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2.11 /usr/bin/composer /usr/bin/composer
RUN echo 'xdebug.mode=coverage' > /etc/php/8.5/mods-available/zz-local.ini && phpenmod zz-local
RUN sed -i 's#^listen = .*#listen = 9000#; s#^;clear_env = no#clear_env = no#' /etc/php/8.5/fpm/pool.d/www.conf
WORKDIR /var/www/app
CMD ["php-fpm8.5", "-F"]
DOCKERFILE
  docker build -q --network host --build-arg https_proxy="$PROXY" -t workspace-app "$WORK"
fi
for s in worker worker-outbox worker-stripe-events; do docker tag workspace-app workspace-$s; done

# phpstan/phpstan has only a GitHub zipball in the lock: build it from git into composer's cache.
export COMPOSER_ALLOW_SUPERUSER=1
composer config --global use-github-api false
REF=$(php -r '$l=json_decode(file_get_contents("composer.lock"),true);foreach($l["packages-dev"] as $p){if($p["name"]==="phpstan/phpstan"){echo $p["dist"]["reference"];}}')
URL="https://api.github.com/repos/phpstan/phpstan/zipball/$REF"
ZIP="$(composer config --global cache-files-dir)/phpstan/phpstan/$(php -r "echo sha1('$URL');").zip"
if [ -n "$REF" ] && [ ! -f "$ZIP" ]; then
  mkdir -p "$(dirname "$ZIP")" "$WORK/phpstan"
  git -C "$WORK/phpstan" init -q
  git -C "$WORK/phpstan" fetch -q --depth 1 https://github.com/phpstan/phpstan.git "$REF"
  git -C "$WORK/phpstan" archive --format=zip --prefix=phpstan-phpstan/ -o "$ZIP" FETCH_HEAD
fi
composer install -q --no-interaction --no-scripts --prefer-source --ignore-platform-reqs

for token in MEET_SERVICE_TOKEN TRANSCRIPT_SERVICE_TOKEN; do
  grep -q "^$token=" .env.local 2>/dev/null || echo "$token=$(openssl rand -hex 32)" >> .env.local
done

git remote set-head origin main >/dev/null 2>&1 || true
# --wait counts a container that has finished as failed, so s3-buckets runs after it.
docker compose up -d --no-build --wait $(docker compose config --services | grep -vx s3-buckets)
docker compose run --rm s3-buckets
docker compose exec -T app git config --global --add safe.directory /var/www/app
[ -f config/jwt/public.pem ] || docker compose exec -T app php bin/console lexik:jwt:generate-keypair -q
docker compose exec -T app php bin/console doctrine:migrations:migrate --no-interaction -q
docker compose exec -T app php bin/console cache:clear -q
rm -rf "$WORK"
