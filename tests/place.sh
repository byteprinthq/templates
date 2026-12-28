#!/usr/bin/env bash
# place.sh up|put|down: a small panel of our own for the tests, with a database of its own. Other panels and their data are never touched.
# Nothing listens anywhere. The passwords are drawn for each place and never leave it.
set -u; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1
net=${PLACE:-byteprint-templates}; db=$net-db; box=$net-panel; label="--label byteprint.for=templates"
panel=${PANEL_IMAGE:-ghcr.io/pterodactyl/panel:v2.0.0}
put() {
    docker exec "$box" sh -c 'rm -rf /app/extensions/templates /tmp/tests; mkdir -p /app/extensions/templates/dist /app/extensions/templates/art /tmp/tests'
    tar --exclude=./node_modules --exclude=./.git --exclude=./.dev --exclude=./src --exclude=./art --exclude='./*.blx' -cf - . | docker exec -i "$box" tar -C /app/extensions/templates -xf -
    # A stand-in for the built page carries our name like the real one, or the extension stops (php/Named.php).
    docker exec "$box" sh -c 'cd /app/extensions/templates; [ -s dist/client.js ] || echo "/* Bloxent by Zrzur, https://zrzur.com */ export default {}" > dist/client.js; mv tests/* /tmp/tests/; rmdir tests'
    docker exec -i "$box" sh -c 'cat > /app/extensions/templates/art/icon.png' < art/icon.png
    docker exec "$box" sh -c 'chown -R nginx:nginx /app/extensions /app/storage /app/var /app/bootstrap/cache; chmod -R a+rX /tmp/tests'
}
case ${1:-} in
up)
    docker inspect "$box" >/dev/null 2>&1 && { put; exit 0; }
    secret=$(head -c 24 /dev/urandom | base64 | tr -dc a-zA-Z0-9)
    docker network create --internal $label "$net" >/dev/null || exit 1
    docker run -d --name "$db" $label --network "$net" --cpu-shares 128 --memory 500m --tmpfs /var/lib/mysql:size=700m -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=panel -e MARIADB_USER=panel -e MARIADB_PASSWORD="$secret" \
        mariadb:11.4 --innodb-buffer-pool-size=128M --innodb-flush-log-at-trx-commit=2 >/dev/null || exit 1
    docker run -d --name "$box" $label --network "$net" --cpu-shares 128 --memory 1500m --entrypoint sleep -e DB_HOST="$db" -e DB_PORT=3306 -e DB_DATABASE=panel -e DB_USERNAME=panel -e DB_PASSWORD="$secret" \
        -e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e APP_URL=https://panel.example.test -e APP_ENV=production -e APP_ENVIRONMENT_ONLY=true -e APP_TIMEZONE=Europe/Berlin -e APP_SERVICE_AUTHOR=bench@example.test \
        -e CACHE_STORE=file -e SESSION_DRIVER=array -e QUEUE_CONNECTION=database -e MAIL_MAILER=array -e LOG_CHANNEL=single -e RECAPTCHA_ENABLED=false "$panel" infinity >/dev/null || exit 1
    for i in $(seq 60); do docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break; sleep 1; done
    docker exec "$box" sh -c 'mkdir -p /app/var /app/bootstrap/cache; touch /app/var/.env; mkdir -p /app/public/assets/extensions; chown -R nginx:nginx /app/var /app/storage /app/bootstrap/cache /app/extensions /app/public/assets/extensions'
    docker exec -u nginx "$box" sh -c 'cd /app; php artisan migrate --force --seed 2>&1 | tail -3'
    put
    docker exec -u nginx "$box" sh -c 'cd /app; php artisan p:extension:enable templates 2>&1 | tail -5'
    ;;
put) put ;;
down) docker rm -f "$box" "$db" >/dev/null 2>&1; docker network rm "$net" >/dev/null 2>&1 ;;
*) echo "place.sh up|put|down" >&2; exit 2 ;;
esac
