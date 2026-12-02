#!/usr/bin/env bash
# Run only during the reviewed cutover to the separate production clones.
set -euo pipefail
source "$HOME/.config/etraces/deploy.env"
: "${ETRACES_API_DIR:?}"
: "${ETRACES_WEB_DIR:?}"
: "${ETRACES_BACKUP_DIR:?}"
php_bin="$(command -v php)"
node_bin="$(command -v node)"
api_dir="$(cd "$ETRACES_API_DIR" && pwd -P)"
web_dir="$(cd "$ETRACES_WEB_DIR" && pwd -P)"
[[ -d "$api_dir/.git" && -d "$web_dir/.git" ]]
[[ -f "$api_dir/.env" && -f "$api_dir/vendor/autoload.php" ]]
[[ -f "$web_dir/node_modules/vite/bin/vite.js" ]]
service_dir="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
staging_dir="$(mktemp -d)"
trap 'rm -rf "$staging_dir"' EXIT
unit_path() {
    local value="$1"
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    value="${value//%/%%}"
    printf '"%s"' "$value"
}
exec_path() {
    local value="$1"
    value="${value//\$/\$\$}"
    unit_path "$value"
}
cat > "$staging_dir/etraces-backend.service" <<EOF
[Unit]
Description=eTraces Laravel backend
[Service]
Type=simple
Environment=$(unit_path "PHP_INI_SCAN_DIR=${PHP_INI_SCAN_DIR:-}:$api_dir")
WorkingDirectory=$(unit_path "$api_dir")
ExecStart=$(exec_path "$php_bin") artisan serve --host=127.0.0.1 --port=8001 --tries=1 --no-interaction
Restart=always
RestartSec=3
KillMode=control-group
[Install]
WantedBy=default.target
EOF
cat > "$staging_dir/etraces-frontend.service" <<EOF
[Unit]
Description=eTraces React frontend
Wants=etraces-backend.service
After=etraces-backend.service
[Service]
Type=simple
Environment=ETRACES_API_TARGET=http://127.0.0.1:8001
WorkingDirectory=$(unit_path "$web_dir")
ExecStart=$(exec_path "$node_bin") $(exec_path "$web_dir/node_modules/vite/bin/vite.js") --host=0.0.0.0 --port=5174 --strictPort
Restart=always
RestartSec=3
KillMode=control-group
[Install]
WantedBy=default.target
EOF
cat > "$staging_dir/etraces-gis-worker.service" <<EOF
[Unit]
Description=eTraces GIS worker
[Service]
Type=simple
Environment=$(unit_path "PHP_INI_SCAN_DIR=${PHP_INI_SCAN_DIR:-}:$api_dir")
WorkingDirectory=$(unit_path "$api_dir")
ExecStart=$(exec_path "$php_bin") artisan queue:work --queue=gis --sleep=2 --tries=1 --timeout=60 --memory=384 --no-interaction
Restart=always
RestartSec=3
KillMode=control-group
TimeoutStopSec=70
[Install]
WantedBy=default.target
EOF
systemd-analyze --user verify "$staging_dir/etraces-backend.service" "$staging_dir/etraces-frontend.service" "$staging_dir/etraces-gis-worker.service"
backup_dir="$ETRACES_BACKUP_DIR/services-$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$backup_dir" "$service_dir"
for name in etraces-backend etraces-frontend etraces-gis-worker; do
    if [[ -f "$service_dir/$name.service" ]]; then
        cp -p "$service_dir/$name.service" "$backup_dir/"
    fi
done
systemctl --user stop etraces-frontend.service etraces-gis-worker.service etraces-backend.service
for name in etraces-backend etraces-frontend etraces-gis-worker; do
    install -m 644 "$staging_dir/$name.service" "$service_dir/$name.service"
done
systemctl --user daemon-reload
systemctl --user enable etraces-backend.service etraces-frontend.service etraces-gis-worker.service
systemctl --user start etraces-backend.service etraces-frontend.service etraces-gis-worker.service
systemctl --user is-active --quiet etraces-backend.service etraces-frontend.service etraces-gis-worker.service
printf 'Service definitions updated. Previous units saved in %s\n' "$backup_dir"
