#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
component="${1:-}"
sha="${2:-}"
[[ "$component" == api || "$component" == web ]]
[[ "$sha" =~ ^[0-9a-f]{40}$ ]]
source "$HOME/.config/etraces/deploy.env"
: "${ETRACES_API_DIR:?Set the separate API production checkout}"
: "${ETRACES_WEB_DIR:?Set the separate web production checkout}"
: "${ETRACES_BACKUP_DIR:?Set the external database backup directory}"
for tool in git php composer node npm gzip curl systemctl flock; do
    command -v "$tool" >/dev/null
 done
api_dir="$(cd "$ETRACES_API_DIR" && pwd -P)"
web_dir="$(cd "$ETRACES_WEB_DIR" && pwd -P)"
[[ "$api_dir" != "$web_dir" ]]
# Require separate Git clones; never operate on the older combined checkout.
[[ -d "$api_dir/.git" && -d "$web_dir/.git" ]]
[[ -f "$api_dir/.env" && -f "$api_dir/vendor/autoload.php" ]]
mkdir -p "$ETRACES_BACKUP_DIR"
backup_dir="$(cd "$ETRACES_BACKUP_DIR" && pwd -P)"
[[ "$backup_dir/" != "$api_dir/"* && "$backup_dir/" != "$web_dir/"* ]]
exec 9>"$backup_dir/deploy.lock"
# Shared across both repositories, unlike GitHub concurrency groups.
flock -w 1200 9
project_dir="$web_dir"
services=(etraces-frontend.service)
if [[ "$component" == api ]]; then
    project_dir="$api_dir"
    services=(etraces-backend.service etraces-frontend.service etraces-gis-worker.service)
    : "${ETRACES_MYSQL_DEFAULTS_FILE:?Set the protected MySQL client config}"
    : "${ETRACES_DB_DATABASE:?Set the production database name}"
    [[ -r "$ETRACES_MYSQL_DEFAULTS_FILE" ]]
    command -v mysqldump >/dev/null
fi
cd "$project_dir"
[[ "$(git branch --show-current)" == main ]] || { echo 'Production must be on main.' >&2; exit 1; }
[[ -z "$(git status --porcelain --untracked-files=normal)" ]] || {
    echo 'Deployment stopped: local changes must be preserved and reconciled first.' >&2; exit 1;
}
case "$(git remote get-url origin)" in
    "https://github.com/elcodered/etraces-$component.git"|"git@github.com:elcodered/etraces-$component.git") ;;
    *) echo 'Unexpected production Git remote.' >&2; exit 1 ;;
esac
for service in "${services[@]}"; do
    [[ "$(systemctl --user show "$service" --property=LoadState --value)" == loaded ]]
done
git fetch --no-tags origin main
if [[ "$(git rev-parse FETCH_HEAD)" != "$sha" ]]; then
    echo 'Skipping superseded commit; a newer main run will deploy.'
    exit 0
fi
git merge-base --is-ancestor HEAD "$sha" || { echo 'Local main has unpushed commits.' >&2; exit 1; }
previous_sha="$(git rev-parse HEAD)"
stamp="$(date -u +%Y%m%dT%H%M%SZ)-$component-${sha:0:12}"
started=0
on_error() {
    local result=$?
    trap - ERR
    if (( started )); then
        if [[ "$component" == api ]]; then
            (cd "$api_dir" && php artisan down --retry=60 --no-interaction) || true
        fi
        systemctl --user stop "${services[@]}" || true
        echo "Deployment failed. Affected services stopped. Previous commit: $previous_sha" >&2
        echo "Inspect logs and backups at $backup_dir before resuming; migrations are not reversed automatically." >&2
    fi
    exit "$result"
}
trap on_error ERR
if [[ "$component" == api ]]; then
    php artisan down --retry=60 --no-interaction
fi
started=1
systemctl --user stop "${services[@]}"
printf '%s\n' "$previous_sha" > "$backup_dir/$stamp.previous-commit"
if [[ "$component" == api ]]; then
    mysqldump --defaults-extra-file="$ETRACES_MYSQL_DEFAULTS_FILE" \
        --single-transaction --quick --no-tablespaces --routines --triggers --events \
        "$ETRACES_DB_DATABASE" | gzip > "$backup_dir/$stamp.sql.gz.partial"
    gzip -t "$backup_dir/$stamp.sql.gz.partial"
    mv "$backup_dir/$stamp.sql.gz.partial" "$backup_dir/$stamp.sql.gz"
fi
git merge --ff-only "$sha"
if [[ "$component" == api ]]; then
    composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
    php artisan config:clear --no-interaction
    php artisan route:clear --no-interaction
    php artisan view:clear --no-interaction
    php artisan event:clear --no-interaction
    php artisan migrate --force --no-interaction
    systemctl --user start etraces-backend.service
    php artisan up --no-interaction
else
    npm ci
    npm run build
fi
systemctl --user start etraces-frontend.service
curl --fail --silent --show-error --retry 15 --retry-connrefused --retry-delay 2 \
    --max-time 10 http://127.0.0.1:8001/api/health > /dev/null
curl --fail --silent --show-error --retry 15 --retry-connrefused --retry-delay 2 \
    --max-time 10 http://127.0.0.1:5174/api/auth/csrf > /dev/null
if [[ "$component" == api ]]; then
    systemctl --user start etraces-gis-worker.service
fi
systemctl --user is-active --quiet "${services[@]}"
started=0
trap - ERR
printf 'Deployed %s %s; previous commit recorded in %s\n' "$component" "$sha" "$backup_dir/$stamp.previous-commit"
