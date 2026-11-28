#!/usr/bin/env bash
# The real-package gate of RELEASING.md: the release being cut updates the
# PUBLISHED package of a previous release, installed from its own published
# files, in the published Docker image, with the signature checked by the key
# built into the application - not a lab key.
#
#   tools/release/real-package-gate.sh <new version> <previous tag> <channel> [image]
#   tools/release/real-package-gate.sh 1.33.0 v1.32.1 stable
#   tools/release/real-package-gate.sh 1.33.0 v1.25.1-beta.1 beta
#
# The new version's files come from dist/ (tools/release/build-package.sh), the
# previous release's from GitHub. Needs Docker, a MySQL the container can reach
# (LAB_DB_*, default 127.0.0.1:33061 root/testroot) and, for the download, a
# token in GH_TOKEN if the repository is private to the runner.
set -uo pipefail

NEW="${1:?new version, e.g. 1.33.0}"
PREV_TAG="${2:?previous tag, e.g. v1.32.1}"
CHANNEL="${3:-stable}"
IMAGE="${4:-panelica/pnlcs-runtime:1.5}"
PREV="${PREV_TAG#v}"

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
WORK="$ROOT/tools/release/.work/realpkg-$CHANNEL"
DIST="$ROOT/dist"
APP=/var/www/pnlcs
CT="pnlcs-realpkg-$CHANNEL"
VOL="pnlcs_realpkg_$CHANNEL"
DB_HOST_PORT="${LAB_DB_PORT:-33061}"
DB_USER="${LAB_DB_USER:-root}"
DB_PASS="${LAB_DB_PASS:-testroot}"
DB="pnlcs_realpkg_$CHANNEL"
PASS=0; FAIL=0
ok()  { echo "PASS  $*"; PASS=$((PASS+1)); }
bad() { echo "FAIL  $*"; FAIL=$((FAIL+1)); }
in_ct()  { docker exec "$CT" "$@"; }
as_www() { docker exec -u www-data -w "$APP" "$CT" "$@"; }
http_code() { docker exec "$CT" curl -s -o /dev/null -w '%{http_code}' -H 'Host: lab.example.test' "http://127.0.0.1$1"; }
wait_http_200() { for i in $(seq 1 30); do [ "$(http_code "$1")" = 200 ] && return 0; sleep 2; done; return 1; }
# Not `docker logs | grep -q`: with pipefail, grep leaving early on the match
# breaks the pipe and the pipeline reports failure although the line is there.
# It cost this gate two false "did not install" reports before being noticed,
# the same trap tools/update-lab/scenario-docker.sh documents.
logs_have() { docker logs "$CT" > "$WORK/.logs" 2>&1; grep -q "$1" "$WORK/.logs"; }
wait_ready() {
    for i in $(seq 1 120); do
        logs_have "Handing off to supervisord" && return 0
        docker inspect -f '{{.State.Running}}' "$CT" 2>/dev/null | grep -q true || return 1
        sleep 2
    done
    return 1
}

for f in "pnlcs-$NEW.tar.gz" "pnlcs-$NEW.release.json" "pnlcs-$NEW.release.json.sig"; do
    [ -f "$DIST/$f" ] || { echo "missing $DIST/$f - build the package first" >&2; exit 64; }
done

rm -rf "$WORK"; mkdir -p "$WORK/prev"

echo "== published files of $PREV_TAG"
API="https://api.github.com/repos/Panelica/pnlcs/releases/tags/$PREV_TAG"
AUTH=(); [ -n "${GH_TOKEN:-}" ] && AUTH=(-H "Authorization: Bearer $GH_TOKEN")
PRERELEASE="$(curl -sS "${AUTH[@]}" "$API" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo !empty($d["prerelease"])?"true":"false";')"
curl -sS "${AUTH[@]}" "$API" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
foreach (($d["assets"] ?? []) as $a) { echo $a["name"], "\t", $a["browser_download_url"], "\n"; }' > "$WORK/prev/assets.tsv"
[ -s "$WORK/prev/assets.tsv" ] || { echo "no assets for $PREV_TAG" >&2; exit 1; }
while IFS=$'\t' read -r name url; do
    curl -sSL "${AUTH[@]}" -o "$WORK/prev/$name" "$url" || exit 1
done < "$WORK/prev/assets.tsv"
ls -l "$WORK/prev" | tail -n +2
ok "downloaded the published assets of $PREV_TAG (prerelease=$PRERELEASE)"

echo "== index: $PREV_TAG (published) and v$NEW (just built)"
php -r '
[$script, $work, $dist, $new, $prevTag, $prev, $pre] = $argv;
$asset = fn (string $dir, string $file): array => [
    "name" => $file,
    "browser_download_url" => "file://".$dir."/".$file,
];
$index = [
    [
        "tag_name" => "v$new", "prerelease" => false, "draft" => false,
        "body" => "Release $new under test.", "html_url" => null, "published_at" => null,
        "assets" => [
            $asset($dist, "pnlcs-$new.tar.gz"),
            $asset($dist, "pnlcs-$new.release.json"),
            $asset($dist, "pnlcs-$new.release.json.sig"),
        ],
    ],
    [
        "tag_name" => $prevTag, "prerelease" => $pre === "true", "draft" => false,
        "body" => "Published release $prev.", "html_url" => null, "published_at" => null,
        "assets" => [
            $asset($work."/prev", "pnlcs-$prev.tar.gz"),
            $asset($work."/prev", "pnlcs-$prev.release.json"),
            $asset($work."/prev", "pnlcs-$prev.release.json.sig"),
        ],
    ],
];
file_put_contents($work."/index.json", json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
' "$WORK" "$DIST" "$NEW" "$PREV_TAG" "$PREV" "$PRERELEASE"

docker rm -f "$CT" >/dev/null 2>&1; docker volume rm "$VOL" >/dev/null 2>&1
php -r '$p=new PDO("mysql:host=127.0.0.1;port=$argv[1]",$argv[2],$argv[3]); $p->exec("DROP DATABASE IF EXISTS `$argv[4]`"); $p->exec("CREATE DATABASE `$argv[4]` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");' "$DB_HOST_PORT" "$DB_USER" "$DB_PASS" "$DB" || { echo "database" >&2; exit 1; }

echo "== first start installs the PUBLISHED $PREV, verified by the built-in key"
# No PNLCS_UPDATE_PUBLIC_KEY: the key compiled into config/updates.php is the
# one that must accept both packages. That is the point of this gate.
docker run -d --name "$CT" --add-host=host.docker.internal:host-gateway \
    -v "$WORK:$WORK:ro" -v "$DIST:$DIST:ro" -v "$VOL:$APP" \
    -e DB_HOST=host.docker.internal -e DB_PORT="$DB_HOST_PORT" -e DB_DATABASE="$DB" -e DB_USERNAME="$DB_USER" -e DB_PASSWORD="$DB_PASS" \
    -e APP_URL=http://lab.example.test -e PNLCS_VERSION="$PREV" \
    -e PNLCS_UPDATE_INDEX_URL="file://$WORK/index.json" \
    "$IMAGE" >/dev/null 2>&1

wait_ready && ok "container started" || { bad "container did not start"; tail -20 "$WORK/.logs" 2>/dev/null; echo "== $PASS passed, $FAIL failed"; exit 1; }
logs_have "installed PNLCS $PREV" && ok "installed the published $PREV from its own package" || bad "first start did not install $PREV"
as_www php -r 'exit(json_decode(file_get_contents(".pnlcs-release.json"),true)["version"]===$argv[1]?0:1);' "$PREV" && ok ".pnlcs-release.json says $PREV, so it came from a signed release" || bad ".pnlcs-release.json does not say $PREV"
[ "$(in_ct cat $APP/VERSION)" = "$PREV" ] && ok "VERSION is $PREV" || bad "VERSION is $(in_ct cat $APP/VERSION)"
as_www php artisan db:seed --force >/dev/null 2>&1
in_ct sh -c "date -Iseconds > $APP/storage/installed.lock && chown www-data:www-data $APP/storage/installed.lock"
as_www php artisan pnlcs:update-health >/dev/null 2>&1 && ok "$PREV is healthy" || bad "$PREV health"
wait_http_200 /admin/login && ok "$PREV serves the admin login (200)" || bad "$PREV admin login (last: $(http_code /admin/login))"

echo "== the $CHANNEL channel offers $NEW"
as_www php artisan tinker --execute="App\Models\Setting::set('update_channel', '$CHANNEL', 'updates');" >/dev/null 2>&1
CHECK="$(in_ct /usr/local/bin/update.sh --check 2>&1)"; echo "$CHECK" | tail -5
echo "$CHECK" | grep -q "$NEW" && ok "the $CHANNEL channel offers $NEW" || bad "$NEW is not offered on $CHANNEL"

echo "== update $PREV -> $NEW with the real package"
in_ct /usr/local/bin/update.sh -v > "$WORK/update.out" 2>&1; CODE=$?
tail -6 "$WORK/update.out"
[ $CODE -eq 0 ] && ok "update succeeded (exit 0)" || bad "update exit $CODE"
[ "$(in_ct cat $APP/VERSION)" = "$NEW" ] && ok "VERSION is $NEW" || bad "VERSION is $(in_ct cat $APP/VERSION)"
grep -qi "signature" "$WORK/update.out" && ok "the updater reports checking the signature" || echo "note  the log does not mention the signature; the refusal path is covered below"
as_www php artisan pnlcs:update-health >/dev/null 2>&1 && ok "health after the update" || bad "health after the update"
wait_http_200 /admin/login && ok "the admin login answers 200 after the update" || bad "admin login after update (last: $(http_code /admin/login))"
in_ct test ! -f $APP/storage/framework/down && ok "the site is up" || bad "the site is in maintenance"
as_www php artisan migrate --force --no-interaction 2>&1 | grep -qi "nothing to migrate" && ok "every migration of $NEW ran" || bad "migrations are not complete after the update"
in_ct test -f $APP/.pnlcs-release.json && ok "the installation is marked as a release installation" || bad "no .pnlcs-release.json"
as_www php -r 'exit(json_decode(file_get_contents(".pnlcs-release.json"),true)["version"]===$argv[1]?0:1);' "$NEW" && ok ".pnlcs-release.json says $NEW" || bad ".pnlcs-release.json does not say $NEW"

echo "== a tampered statement is refused by the built-in key"
# Two things this has to get right, both learned the hard way:
#
#   - The offer must be NEWER than what is installed, or the updater simply has
#     nothing to do and exits 0, which reads like acceptance. The tampered
#     statement therefore claims the next patch version.
#   - The index URL has to reach PHP. update.sh runs artisan through `su`,
#     which resets the environment, so an env var passed to `docker exec` never
#     arrives; the command is run directly as www-data here instead.
TAMPER_VERSION="$(php -r '[$v] = array_slice($argv, 1); $p = explode(".", $v); $p[2] = ((int) $p[2]) + 1; echo implode(".", $p);' "$NEW")"
mkdir -p "$WORK/tampered"
cp "$DIST/pnlcs-$NEW.tar.gz" "$WORK/tampered/pnlcs-$TAMPER_VERSION.tar.gz"
cp "$DIST/pnlcs-$NEW.release.json.sig" "$WORK/tampered/pnlcs-$TAMPER_VERSION.release.json.sig"
php -r '
[$script, $from, $to, $version, $package] = $argv;
$d = json_decode(file_get_contents($from), true);
$d["version"] = $version;          // the statement no longer matches its signature
$d["package"] = $package;
file_put_contents($to, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
' "$DIST/pnlcs-$NEW.release.json" "$WORK/tampered/pnlcs-$TAMPER_VERSION.release.json" "$TAMPER_VERSION" "pnlcs-$TAMPER_VERSION.tar.gz"
php -r '
[$script, $work, $version, $out] = $argv;
$asset = fn (string $file): array => ["name" => $file, "browser_download_url" => "file://".$work."/tampered/".$file];
file_put_contents($out, json_encode([[
    "tag_name" => "v$version", "prerelease" => false, "draft" => false,
    "body" => "Tampered statement, must be refused.", "html_url" => null, "published_at" => null,
    "assets" => [
        $asset("pnlcs-$version.tar.gz"),
        $asset("pnlcs-$version.release.json"),
        $asset("pnlcs-$version.release.json.sig"),
    ],
]], JSON_UNESCAPED_SLASHES));
' "$WORK" "$TAMPER_VERSION" "$WORK/index-tampered.json"

# The index is read through the cached config, so an env var handed to a later
# `docker exec` is ignored: the file the container was started with is what it
# reads. It is rewritten here instead - the mount is read-only to the
# container, not to us - and put back afterwards.
cp "$WORK/index.json" "$WORK/index.real.json"
cp "$WORK/index-tampered.json" "$WORK/index.json"
TAMPER="$(in_ct /usr/local/bin/update.sh 2>&1)"; TCODE=$?
cp "$WORK/index.real.json" "$WORK/index.json"
echo "$TAMPER" | tail -4
[ $TCODE -ne 0 ] && ok "the edited statement is refused (exit $TCODE)" || bad "the tampered package was accepted"
echo "$TAMPER" | grep -qiE "signature|signed" && ok "the refusal names the signature" || bad "the refusal does not name the signature"
[ "$(in_ct cat $APP/VERSION)" = "$NEW" ] && ok "VERSION is still $NEW after the refusal" || bad "VERSION moved to $(in_ct cat $APP/VERSION)"

echo
echo "== $CHANNEL: $PASS passed, $FAIL failed"
docker rm -f "$CT" >/dev/null 2>&1; docker volume rm "$VOL" >/dev/null 2>&1
[ $FAIL -eq 0 ]
