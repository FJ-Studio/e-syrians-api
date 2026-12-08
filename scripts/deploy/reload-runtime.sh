#!/usr/bin/env bash
set -euo pipefail

# Reviewed Forge deployment hook only. This does not run migrations, install
# anything, or change rollout switches. Supervisor must already manage Horizon.
project_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$project_root"
php_binary="${FORGE_PHP:-php}"

# Graceful: finish current jobs and let Supervisor start fresh worker code.
# Stop on failure rather than reporting a successful partial runtime reload.
"$php_binary" artisan horizon:terminate --no-interaction
"$php_binary" artisan octane:reload --no-interaction
