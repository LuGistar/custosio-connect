#!/usr/bin/env bash
# Throwaway Joomla lab for the connector package. See README.md.
set -euo pipefail
export MSYS_NO_PATHCONV=1

JOOMLA= PHPV= DB= ZIP= PHAR= UPSTREAM= VERSION= FEED_BASE= CHANNEL= FORK=
for arg in "$@"; do
	case "$arg" in
		--joomla=*) JOOMLA=${arg#*=} ;;
		--php=*) PHPV=${arg#*=} ;;
		--db=*) DB=${arg#*=} ;;
		--zip=*) ZIP=${arg#*=} ;;
		--phpunit=*) PHAR=${arg#*=} ;;
		--upstream=*) UPSTREAM=${arg#*=} ;;
		--version=*) VERSION=${arg#*=} ;;
		--feed-base=*) FEED_BASE=${arg#*=} ;;
		--channel=*) CHANNEL=${arg#*=} ;;
		--fork=*) FORK=${arg#*=} ;;
		*) echo "Unknown argument: $arg" >&2; exit 2 ;;
	esac
done

# Only digest-pinned images are accepted.
case "$JOOMLA/$PHPV" in
	5.4.12/8.3) WEB_IMAGE=joomla@sha256:ef2a732e5a617c17c3520a997e5790e7274e8a619d7bc043153b1396a89c6751 ;;
	6.2.2/8.4) WEB_IMAGE=joomla@sha256:3cf32db257d49ed3927a11964468022c1a2a6107c1a22cd404bd409895a82e7b ;;
	*) echo "No pinned image for Joomla '$JOOMLA' / PHP '$PHPV'" >&2; exit 2 ;;
esac
case "$DB" in
	mariadb:11.4) DB_IMAGE=mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0 ;;
	*) echo "No pinned image for database '$DB'" >&2; exit 2 ;;
esac
[ -f "$ZIP" ] || { echo "--zip must name the connector package" >&2; exit 2; }
# The version under test decides which update site the package has to record.
case "$VERSION" in
	*-fork.*) SITE= ;;
	*-beta* | *-rc*) SITE=$FEED_BASE/beta.xml ;;
	?*) SITE=$FEED_BASE/stable.xml ;;
	*) echo "--version must name the version of --zip" >&2; exit 2 ;;
esac
[ -z "$SITE" ] || [ -n "$FEED_BASE" ] || { echo "--feed-base is needed for $VERSION" >&2; exit 2; }
if [ -n "$CHANNEL" ]; then
	[ -d "$CHANNEL/pkgs" ] && [ -d "$CHANNEL/feeds" ] && [ -f "$FORK" ] && [ -n "$UPSTREAM" ] ||
		{ echo "--channel needs pkgs/ and feeds/, and --fork and --upstream" >&2; exit 2; }
fi
# The upgrade checks start from the official upstream package.
if [ -n "$UPSTREAM" ]; then
	echo "396dbfa0dae1dfe0a836673f7ac6d594fe10f12723f4fb801c6d7dca97b0b934 *$UPSTREAM" | sha256sum -c --quiet ||
		{ echo "--upstream is not the official 1.2.2 package" >&2; exit 2; }
fi

REPO=$(cd "$(dirname "$0")/../.." && pwd)
host_path() { if command -v cygpath >/dev/null; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
random() { od -An -N16 -tx1 /dev/urandom | tr -d ' \n'; }

ID=pnptc3-$(date +%H%M%S)-$$
NET=$ID-net WEB=$ID-web DBC=$ID-db UPD=$ID-upd

cleanup() {
	code=$?
	docker rm -fv "$WEB" "$DBC" "$UPD" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
	left=$(docker ps -aq --filter "name=$ID"; docker network ls -q --filter "name=$ID")
	[ -z "$left" ] && echo "cleanup: nothing left for $ID" || { echo "cleanup: LEFTOVERS for $ID" >&2; code=1; }
	echo "exit code: $code"
	exit "$code"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

export DB_PASS; DB_PASS=$(random)
export ADMIN_PASS; ADMIN_PASS=$(random)

echo "run $ID: Joomla $JOOMLA, PHP $PHPV, $DB"
echo "web image: $WEB_IMAGE"
echo "db image:  $DB_IMAGE"
echo "package sha256: $(sha256sum "$ZIP" | cut -d' ' -f1)"
echo "harness commit: $(git -C "$(host_path "$REPO")" rev-parse HEAD) (dirty files: $(git -C "$(host_path "$REPO")" status --porcelain | wc -l))"

docker network create --internal "$NET" >/dev/null
MARIADB_ROOT_PASSWORD=$DB_PASS docker run -d --pull=never --name "$DBC" --network "$NET" --network-alias db \
	--tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD -e MARIADB_DATABASE=joomla "$DB_IMAGE" >/dev/null
# The entrypoint needs database settings to unpack Joomla; without a site name it does not install on its own.
JOOMLA_DB_PASSWORD=$DB_PASS docker run -d --pull=never --name "$WEB" --network "$NET" \
	--network-alias sums.test --network-alias untrusted.test --network-alias getpanopticon.com --tmpfs /var/www/html --tmpfs /app \
	-e JOOMLA_DB_HOST=db -e JOOMLA_DB_USER=root -e JOOMLA_DB_PASSWORD -e JOOMLA_DB_NAME=joomla \
	--entrypoint sh "$WEB_IMAGE" -c \
	'cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" && exec /entrypoint.sh apache2-foreground' >/dev/null

for i in $(seq 1 90); do
	[ "$(docker inspect -f '{{.State.Running}}' "$WEB")" = true ] || { echo "web container stopped" >&2; docker logs "$WEB" >&2; exit 1; }
	docker exec "$DBC" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 &&
		docker exec "$WEB" sh -c 'test -f installation/joomla.php && test ! -e .joomla-initializing && curl -s -o /dev/null http://127.0.0.1/' && break
	[ "$i" -lt 90 ] || { echo "stack did not become ready" >&2; docker logs "$WEB" >&2; exit 1; }
	sleep 2
done

as_www() { docker exec -u www-data -e DB_PASS -e ADMIN_PASS \
	-e "PNPTC_VERSION=$VERSION" -e "PNPTC_SITE=$SITE" -e JTEST_DB_HOST=db -e JTEST_DB_USER=root -e "JTEST_DB_PASSWORD=$DB_PASS" -e JTEST_DB_NAME=joomla -e JTEST_DB_PREFIX=jtest_ \
	"$@"; }

echo "--- install Joomla"
as_www "$WEB" sh -c 'php installation/joomla.php install --site-name=pnptc3 --admin-user=Admin --admin-username=admin \
	--admin-password="$ADMIN_PASS" --admin-email=admin@example.com --db-type=mysqli --db-host=db --db-user=root \
	--db-pass="$DB_PASS" --db-name=joomla --db-prefix=jtest_ --db-encryption=0 --public-folder="" --no-interaction >/dev/null'
docker exec "$WEB" rm -rf /var/www/html/installation
docker exec "$WEB" php -r 'foreach (["display_errors","error_reporting","zend.exception_ignore_args"] as $k) echo "php $k=", var_export(ini_get($k), true), PHP_EOL; echo "PHP ", PHP_VERSION, PHP_EOL;'

tar -C "$REPO" -cf - tests plugins component phpunit-integration.xml | docker exec -i "$WEB" tar -C /app -xf -
# docker cp cannot write into tmpfs mounts, so /tmp (container layer) receives the files.
docker cp "$(host_path "$ZIP")" "$WEB:/tmp/connector.zip"
docker exec "$WEB" chmod 644 /tmp/connector.zip

docker exec "$WEB" sh /app/tests/joomla/tls.sh

if [ -n "$CHANNEL" ]; then
	echo "--- update channel"
	# Its own container on the internal network. The upstream hosts resolve to it too, so that a request is seen.
	docker run -d --pull=never --name "$UPD" --network "$NET" --network-alias updates.test \
		--network-alias cdn.akeeba.com --network-alias akeeba-cdn.s3.amazonaws.com --network-alias github.com \
		--network-alias release-assets.githubusercontent.com --tmpfs /var/www/html \
		--entrypoint sh "$WEB_IMAGE" -c 'while [ ! -f /tmp/ready ]; do sleep 1; done; exec php /tmp/update-server.php' >/dev/null
	docker exec "$UPD" mkdir /tmp/srv
	tar -C "$CHANNEL" -cf - pkgs feeds | docker exec -i "$UPD" tar -C /tmp/srv -xf -
	docker exec "$WEB" cat /tmp/pnptc-tls/updates.pem | docker exec -i "$UPD" sh -c 'umask 077; cat > /tmp/updates.pem'
	docker exec -i "$UPD" sh -c 'cat > /tmp/update-server.php' < "$REPO/tests/joomla/update-server.php"
	docker exec "$UPD" touch /tmp/ready
	docker exec "$WEB" mkdir /tmp/channel
	for file in "$CHANNEL"/pkgs/*.zip "$FORK" "$UPSTREAM"; do
		docker cp "$(host_path "$file")" "$WEB:/tmp/channel/$(basename "$file")"
		echo "package $(basename "$file") sha256 $(sha256sum "$file" | cut -d' ' -f1)"
	done
	# Joomla unpacks a package next to it.
	docker exec "$WEB" sh -c 'chmod -R a+rX /tmp/channel && chmod 1777 /tmp/channel'
	for i in $(seq 1 30); do
		docker exec "$WEB" curl -sf -o /dev/null https://updates.test/_log && break
		[ "$i" -lt 30 ] || { echo "update server did not come up" >&2; docker logs "$UPD" >&2; exit 1; }
		sleep 1
	done
	as_www "$WEB" php /app/tests/joomla/check.php channel
	exit
fi

echo "--- connector checks"
status=0
# The upstream fixtures hard-code passwords; replace them in the container's copy only.
export USER_PASS; USER_PASS="Aa1!$(random)"
docker exec -e ADMIN_PASS -e USER_PASS "$WEB" sh -c 'cd /app/tests/integration/src &&
	sed -i "s/N0t-A-Super-User-Passw0rd!/$USER_PASS/" SiteFixtures.php &&
	sed -i "s/Integr8tion-Test-Passw0rd!/$ADMIN_PASS/" Tests/BackendTokenDisplayTest.php'

as_www "$WEB" php /app/tests/joomla/check.php run || status=1

echo "--- upstream integration suite"
if [ -n "$PHAR" ]; then
	echo "phpunit sha256: $(sha256sum "$PHAR" | cut -d' ' -f1)"
	docker cp "$(host_path "$PHAR")" "$WEB:/tmp/phpunit.phar"
	docker exec "$WEB" chmod 644 /tmp/phpunit.phar
	# The suite downloads arbitrary files as the core package, which a TUF source would reject.
	as_www "$WEB" php /app/tests/joomla/check.php core-source collection >/dev/null
	as_www "$WEB" sh -c 'cd /app && PANOPTICON_BASE_URL=http://127.0.0.1/api/index.php \
		PANOPTICON_API_TOKEN="$(cat /tmp/pnptc-token)" php /tmp/phpunit.phar -c phpunit-integration.xml \
		--colors=never --display-skipped' || status=1
	as_www "$WEB" php /app/tests/joomla/check.php core-source tuf >/dev/null
else
	echo "NOT_RUN upstream-suite (no --phpunit given)"
fi

echo "--- uninstall checks"
as_www "$WEB" php /app/tests/joomla/check.php uninstall || status=1

echo "--- upgrade from upstream 1.2.2"
if [ -n "$UPSTREAM" ]; then
	docker cp "$(host_path "$UPSTREAM")" "$WEB:/tmp/upstream.zip"
	docker exec "$WEB" chmod 644 /tmp/upstream.zip
	as_www "$WEB" php /app/tests/joomla/check.php upgrade || status=1
	as_www "$WEB" php /app/tests/joomla/check.php uninstall || status=1
else
	echo "NOT_RUN upgrade (no --upstream given)"
fi

exit "$status"
