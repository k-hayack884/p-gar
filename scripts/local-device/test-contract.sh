#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
config="${ROOT}/frontend/vite.config.ts"
runbook="${ROOT}/docs/local-device-test.md"
start="${ROOT}/scripts/local-device/start.sh"
check="${ROOT}/scripts/local-device/check.sh"

require() {
  local file="$1" text="$2" label="$3"
  if ! grep -Fq -- "$text" "$file"; then
    printf 'FAIL %s\n' "$label" >&2
    return 1
  fi
  printf 'PASS %s\n' "$label"
}

require "$config" "allowedHosts: ['.ts.net']" 'vite preview allows tailnet hosts'
# shellcheck disable=SC2016
require "$start" 'lsof -nP -iTCP:"${port}" -sTCP:LISTEN' 'start checks ports before launching'
# shellcheck disable=SC2016
require "$start" 'assert_port_available "${API_PORT}"' 'start checks API port before launch'
# shellcheck disable=SC2016
require "$start" 'assert_port_available "${FRONTEND_PORT}"' 'start checks preview port before launch'
require "$start" '--tries=1' 'API port is fixed'
# shellcheck disable=SC2016
require "$check" ': > "${COOKIE_JAR}"' 'cookie jar is cleared on exit'
# shellcheck disable=SC2016
require "$check" '"${BASE_URL}/api/auth/me"' 'health check reaches API'
# shellcheck disable=SC2016
require "$check" 'check_http_status /api/auth/me "${health_status}" 401' 'health check expects unauthenticated API response'
require "$check" 'unauthenticated HTTP 401' 'public-key 200 is handled explicitly'
require "$runbook" 'mysql:8.4' 'runbook defaults to MySQL 8.4'
require "$runbook" 'SESSION_SECURE_COOKIE=true' 'runbook enables secure session cookies'
require "$runbook" '購読が失効したときの処理が止まるため非推奨' 'runbook warns against SQLite'
require "$runbook" 'orderByDesc("id")->value("id")' 'runbook retrieves subscription ID only'
require "$runbook" '22:00〜06:59 に seed した場合は、07:00 以降にもう一度 seed してから dispatch します。' 'runbook refreshes the seed before daytime dispatch'
require "$runbook" 'localStorage' 'runbook explains same-origin frontend configuration'
# shellcheck disable=SC2016
require "$runbook" '「通知設定」（`/settings/notifications`）を開いて「購読する」を選び' 'runbook gives the iPhone subscription path'
if grep -Fq '別担当の変更がこのブランチに取り込まれていることを確認' "$runbook"; then
  printf 'FAIL stale integration instruction remains\n' >&2
  exit 1
fi
printf 'PASS stale integration instruction removed\n'
