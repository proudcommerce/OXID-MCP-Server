#!/bin/bash
# pc-mcp-oxid launcher
#
# Picks php binary from (priority):
#   1. $PC_MCP_OXID_PHP_BIN
#   2. "php_bin" in $PWD/pc-mcp-oxid.json
#   3. "php" from PATH
#
# Special handling: when php_bin starts with "ddev", server.php and a runtime
# config file are copied into .ddev/ of the project and host paths are
# translated to container paths (/var/www/html/...). This is required because
# ddev-php only sees files inside the project mount.

set -e

SCRIPT_DIR="$HOME/.claude/mcp/pc-mcp-oxid"
SCRIPT="$SCRIPT_DIR/server.php"
CONFIG_FILE="$PWD/pc-mcp-oxid.json"
PHP_BIN="${PC_MCP_OXID_PHP_BIN:-}"

# Read php_bin from config if not overridden by env
if [ -z "$PHP_BIN" ] && [ -f "$CONFIG_FILE" ] && command -v python3 >/dev/null 2>&1; then
    PHP_BIN=$(python3 -c "import json; print(json.load(open('$CONFIG_FILE')).get('php_bin',''))" 2>/dev/null || echo "")
fi

[ -z "$PHP_BIN" ] && PHP_BIN="php"

# Non-ddev: run host-side directly
if [[ "$PHP_BIN" != ddev* ]]; then
    # shellcheck disable=SC2086
    exec $PHP_BIN "$SCRIPT"
fi

# ddev mode: stage files inside project .ddev/ and use container paths
if [ ! -d "$PWD/.ddev" ]; then
    echo "pc-mcp-oxid: $PWD/.ddev not found; php_bin='$PHP_BIN' requires a ddev project" >&2
    exit 1
fi
if [ ! -f "$CONFIG_FILE" ]; then
    echo "pc-mcp-oxid: $CONFIG_FILE not found (needed to translate paths for ddev)" >&2
    exit 1
fi

STAGE_DIR="$PWD/.ddev/.pc-mcp-oxid"
mkdir -p "$STAGE_DIR"
cp "$SCRIPT" "$STAGE_DIR/server.php"

# Build runtime config with container-translated oxid_source_path.
# Host $PWD is mounted as /var/www/html inside the container.
PROJECT_ROOT="$PWD"
python3 - "$CONFIG_FILE" "$PROJECT_ROOT" "$STAGE_DIR/runtime.json" <<'PYEOF'
import json, os, sys
cfg_path, project_root, out_path = sys.argv[1], sys.argv[2], sys.argv[3]
with open(cfg_path) as f:
    cfg = json.load(f)
host_src = cfg.get("oxid_source_path", "")
if host_src.startswith(project_root):
    rel = host_src[len(project_root):].lstrip("/")
    cfg["oxid_source_path"] = "/var/www/html/" + rel
else:
    sys.stderr.write(
        f"pc-mcp-oxid: oxid_source_path '{host_src}' is outside project root "
        f"'{project_root}' — cannot translate for ddev\n"
    )
    sys.exit(1)
# php_bin is meaningless inside the container
cfg.pop("php_bin", None)
with open(out_path, "w") as f:
    json.dump(cfg, f, indent=2)
PYEOF

CONTAINER_SCRIPT="/var/www/html/.ddev/.pc-mcp-oxid/server.php"
CONTAINER_CONFIG="/var/www/html/.ddev/.pc-mcp-oxid/runtime.json"

# shellcheck disable=SC2086
exec $PHP_BIN "$CONTAINER_SCRIPT" "--config=$CONTAINER_CONFIG"
