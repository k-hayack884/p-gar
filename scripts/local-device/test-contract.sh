#!/usr/bin/env bash
# Static contract checks plus stubbed PID, port, and HTTP-status behavior; real services remain a manual runbook check.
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
require "$start" 'api) assert_port_available "${API_PORT}" ;;' 'start checks API port only when needed'
# shellcheck disable=SC2016
require "$start" 'frontend) assert_port_available "${FRONTEND_PORT}" ;;' 'start checks preview port only when needed'
# shellcheck disable=SC2016
require "$start" 'process_matches "${name}" "${old_pid}" "${old_started:-}"' 'start recognizes its running services before port checks'
require "$start" '--tries=1' 'API port is fixed'
# shellcheck disable=SC2016
require "$check" ': > "${COOKIE_JAR}"' 'cookie jar is cleared on exit'
# shellcheck disable=SC2016
require "$check" '"${BASE_URL}/api/auth/me"' 'health check reaches API'
# shellcheck disable=SC2016
require "$check" 'check_http_status /api/auth/me "${health_status}" 401' 'health check expects unauthenticated API response'
require "$check" 'unauthenticated HTTP 401' 'public-key 200 is handled explicitly'
require "$runbook" 'mysql:8.4' 'runbook defaults to MySQL 8.4'
require "$runbook" 'backend/.env.bak-local-device.*' 'runbook backs up existing environment settings'
# shellcheck disable=SC2016
require "$runbook" 'attempt <= 60' 'runbook bounds the MySQL readiness wait'
require "$runbook" 'SESSION_SECURE_COOKIE=true' 'runbook enables secure session cookies'
require "$runbook" '購読が失効したときの処理が止まるため非推奨' 'runbook warns against SQLite'
require "$runbook" 'orderByDesc("id")->value("id")' 'runbook retrieves subscription ID only'
require "$runbook" '22:00〜06:59 に seed した場合は、07:00 以降にもう一度 seed してから dispatch します。' 'runbook refreshes the seed before daytime dispatch'
require "$runbook" 'localStorage' 'runbook explains same-origin frontend configuration'
require "$runbook" '実サービスの起動までは検証しない' 'runbook states the contract check limitation'
# shellcheck disable=SC2016
require "$runbook" '「通知設定」（`/settings/notifications`）を開いて「購読する」を選び' 'runbook gives the iPhone subscription path'
if grep -Fq '別担当の変更がこのブランチに取り込まれていることを確認' "$runbook"; then
  printf 'FAIL stale integration instruction remains\n' >&2
  exit 1
fi
printf 'PASS stale integration instruction removed\n'

python3 - "$check" <<'PY'
import os
from pathlib import Path
import subprocess
import sys
import tempfile

check = Path(sys.argv[1])
with tempfile.TemporaryDirectory(prefix="local-device-check-contract-") as directory:
    stub = Path(directory) / "curl"
    stub.write_text("""#!/bin/sh
for argument do url=$argument; done
case "$url" in
  */api/auth/me) printf '%s' "${HEALTH_STATUS:-401}" ;;
  */api/orchid/push/public-key) printf '%s' "${PUBLIC_KEY_STATUS:-401}" ;;
  *) exit 3 ;;
esac
""")
    stub.chmod(0o700)
    environment = dict(os.environ, PATH=f"{directory}:{os.environ['PATH']}")
    passed = subprocess.run([str(check), "https://contract.invalid"], env=environment,
                            text=True, capture_output=True)
    if passed.returncode != 0 or "PASS /api/auth/me (HTTP 401)" not in passed.stdout:
        raise SystemExit("FAIL check.sh accepts the expected stubbed 401 responses")
    rejected = subprocess.run([str(check), "https://contract.invalid"],
                              env=dict(environment, PUBLIC_KEY_STATUS="200"),
                              text=True, capture_output=True)
    if rejected.returncode == 0 or "expected unauthenticated HTTP 401" not in rejected.stdout:
        raise SystemExit("FAIL check.sh rejects an unauthenticated public-key 200")
print("PASS check.sh behavior with stubbed HTTP statuses")

start = check.with_name("start.sh")
with tempfile.TemporaryDirectory(prefix="local-device-start-contract-") as directory:
    root = Path(directory) / "repo"
    (root / "scripts/local-device").mkdir(parents=True)
    (root / "backend").mkdir()
    (root / "backend/.env").write_text("APP_ENV=local\n")
    (root / "frontend/dist").mkdir(parents=True)
    (root / "frontend/dist/index.html").write_text("stub\n")
    vite = root / "frontend/node_modules/.bin/vite"
    vite.parent.mkdir(parents=True)
    vite.write_text("#!/bin/sh\nexit 0\n")
    vite.chmod(0o700)
    copied_start = root / "scripts/local-device/start.sh"
    copied_start.write_bytes(start.read_bytes())
    copied_start.chmod(0o700)

    bin_dir = Path(directory) / "bin"
    bin_dir.mkdir()
    (bin_dir / "lsof").write_text("#!/bin/sh\nexit 0\n")
    (bin_dir / "lsof").chmod(0o700)
    (bin_dir / "ps").write_text("""#!/bin/bash
pid=''
format=''
while [ "$#" -gt 0 ]; do
  case "$1" in
    -p) pid=$2; shift 2 ;;
    -o) format=$2; shift 2 ;;
    *) shift ;;
  esac
done
if [[ "$format" == lstart= ]]; then
  printf '%s\\n' 'Mon Jan  1 00:00:00 2026'
else
  case "$pid" in
    91001) printf '%s\\n' 'php artisan serve --host=127.0.0.1' ;;
    91002) printf '%s\\n' 'php artisan queue:work' ;;
    91003) printf '%s\\n' 'node vite preview --host 127.0.0.1' ;;
    *) printf '%s\\n' 'bash mock-nohup php artisan schedule:work' ;;
  esac
fi
""")
    (bin_dir / "ps").chmod(0o700)
    (bin_dir / "nohup").write_text("#!/bin/sh\nexit 0\n")
    (bin_dir / "nohup").chmod(0o700)

    state = Path(directory) / "state"
    state.mkdir()
    timestamp = "Mon Jan  1 00:00:00 2026"
    for service, pid in (("api", 91001), ("queue", 91002), ("frontend", 91003)):
        (state / f"{service}.pid").write_text(f"{pid}|{timestamp}\n")
    environment = dict(os.environ, PATH=f"{bin_dir}:{os.environ['PATH']}",
                       LOCAL_DEVICE_STATE_DIR=str(state), TMPDIR=directory)
    result = subprocess.run([str(copied_start), "start", "--with-scheduler"],
                            env=environment, text=True, capture_output=True, timeout=10)
    if result.returncode != 0 or "Started scheduler." not in result.stdout:
        raise SystemExit("FAIL start.sh adds scheduler while its stage-one services occupy both ports")
    if "Port " in result.stderr:
        raise SystemExit("FAIL start.sh rejected its own running services as occupied ports")
print("PASS start.sh adds scheduler when its stage-one services are running")
PY
