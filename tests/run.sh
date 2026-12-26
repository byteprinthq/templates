#!/usr/bin/env bash
# run.sh [panel] [part ...]: every test, in a small panel of their own (place.sh): they turn the clock, break work off in the middle and change settings.
# The first word is only there to be called like the tests of the other extensions. KEEP=1 leaves the panel there for the next time.
set -u; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1; shift 2>/dev/null; bad=0
[ -n "${KEEP:-}" ] || trap 'bash tests/place.sh down' EXIT; trap 'exit 143' INT TERM HUP
said=$(bash tests/place.sh up 2>&1) || { echo "$said"; echo "NOT RUN: no panel for the tests"; exit 1; }
for part in ${*:-secrets circle breaks files rights fresh others}; do
    # The tables of the published extensions, where they lie beside this repository.
    if [ "$part" = others ]; then
        published="${PUBLISHED:-../../publish/out}"
        [ -d "$published" ] || { echo "others: skipped, the published extensions are not beside this repository"; continue; }
        (cd "$published" && tar -cf - */database/migrations) | docker exec -i "${PLACE:-byteprint-templates}-panel" sh -c 'mkdir -p /tmp/tests/published && tar -xf - -C /tmp/tests/published && chmod -R a+rX /tmp/tests/published'
    fi
    out=$(docker exec -u nginx -e ONLY="${ONLY:-}" "${PLACE:-byteprint-templates}-panel" timeout 900 php -d memory_limit=512M "/tmp/tests/$part.php" 2>&1); code=$?
    echo "$part: $(echo "$out" | tail -1)"; [ $code = 0 ] || { echo "$out" | head -${LINES_:-60}; bad=1; }
done
exit $bad
