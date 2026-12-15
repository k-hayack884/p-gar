#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
BACKEND_DIR="${REPO_ROOT}/backend"
FRONTEND_DIR="${REPO_ROOT}/frontend"
API_PORT="${API_PORT:-8000}"
FRONTEND_PORT="${FRONTEND_PORT:-4173}"
STATE_DIR="${LOCAL_DEVICE_STATE_DIR:-${TMPDIR:-/tmp}/p-gar-local-device-$(id -u)-${REPO_ROOT##*/}}"
ACTION="${1:-start}"
WITH_SCHEDULER=false
STARTED_SERVICES=()

usage() {
  printf 'Usage: %s [start [--with-scheduler] | stop]\n' "$0" >&2
  exit 2
}

case "${ACTION}" in
  start)
    if [[ "$#" -gt 2 ]]; then
      usage
    fi
    if [[ "$#" -eq 2 ]]; then
      [[ "${2}" == '--with-scheduler' ]] || usage
      WITH_SCHEDULER=true
    fi
    ;;
  stop)
    [[ "$#" -eq 1 ]] || usage
    ;;
  *)
    usage
    ;;
esac

umask 077
mkdir -p "${STATE_DIR}"
chmod 700 "${STATE_DIR}"

pid_file() { printf '%s/%s.pid' "${STATE_DIR}" "$1"; }
log_file() { printf '%s/%s.log' "${STATE_DIR}" "$1"; }

assert_port_available() {
  local port="$1"
  if ! command -v lsof >/dev/null 2>&1; then
    printf '%s\n' 'lsof is required to check local ports.' >&2
    return 1
  fi
  if lsof -nP -iTCP:"${port}" -sTCP:LISTEN >/dev/null 2>&1; then
    printf 'Port %s is already in use by an unrecognized listener.\n' "${port}" >&2
    return 1
  fi
}

process_matches() {
  local name="$1" pid="$2" expected_start="$3" actual_start command
  actual_start="$(ps -p "${pid}" -o lstart= 2>/dev/null | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' || true)"
  [[ -n "${actual_start}" && "${actual_start}" == "${expected_start}" ]] || return 1
  command="$(ps -p "${pid}" -o command= 2>/dev/null || true)"
  case "${name}" in
    api) [[ "${command}" == *"artisan serve"* ]] ;;
    queue) [[ "${command}" == *"artisan queue:work"* ]] ;;
    scheduler) [[ "${command}" == *"artisan schedule:work"* ]] ;;
    frontend) [[ "${command}" == *"vite preview"* || "${command}" == *"run preview"* ]] ;;
    *) return 1 ;;
  esac
}

stop_one() {
  local name="$1" file pid started
  file="$(pid_file "${name}")"
  [[ -f "${file}" ]] || return 0
  IFS='|' read -r pid started < "${file}" || true
  if [[ "${pid:-}" =~ ^[0-9]+$ ]] && process_matches "${name}" "${pid}" "${started:-}"; then
    kill "${pid}" || return 1
    for _ in 1 2 3 4 5; do
      process_matches "${name}" "${pid}" "${started:-}" || break
      sleep 1
    done
    if process_matches "${name}" "${pid}" "${started:-}"; then
      printf 'Still running: %s.\n' "${name}" >&2
      return 1
    fi
    printf 'Stopped %s.\n' "${name}"
  else
    printf 'No matching process for %s.\n' "${name}"
  fi
  : > "${file}"
}

start_one() {
  local name="$1" workdir="$2"; shift 2
  local file pid started old_pid old_started
  file="$(pid_file "${name}")"
  if [[ -f "${file}" ]]; then
    IFS='|' read -r old_pid old_started < "${file}" || true
    if [[ "${old_pid:-}" =~ ^[0-9]+$ ]] && process_matches "${name}" "${old_pid}" "${old_started:-}"; then
      printf '%s is already running.\n' "${name}"
      return 0
    fi
  fi

  case "${name}" in
    api) assert_port_available "${API_PORT}" ;;
    frontend) assert_port_available "${FRONTEND_PORT}" ;;
  esac

  : >> "$(log_file "${name}")"
  chmod 600 "$(log_file "${name}")"
  pid="$(
    (
      cd "${workdir}"
      nohup "$@" >> "$(log_file "${name}")" 2>&1 </dev/null &
      printf '%s' "$!"
    )
  )"
  started="$(ps -p "${pid}" -o lstart= 2>/dev/null | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' || true)"
  if [[ -z "${started}" ]]; then
    : > "${file}"
    printf 'Could not start %s. See its private log file.\n' "${name}" >&2
    return 1
  fi
  printf '%s|%s\n' "${pid}" "${started}" > "${file}"
  STARTED_SERVICES+=("${name}")
  printf 'Started %s.\n' "${name}"
}

cleanup_partial_start() {
  local status="$?"
  local name
  trap - ERR
  if [[ "${status}" -ne 0 ]]; then
    for name in "${STARTED_SERVICES[@]}"; do
      stop_one "${name}" || true
    done
  fi
  return "${status}"
}

case "${ACTION}" in
  start)
    [[ -f "${BACKEND_DIR}/.env" ]] || { printf '%s\n' 'backend/.env is missing.' >&2; exit 1; }
    [[ -f "${FRONTEND_DIR}/dist/index.html" ]] || { printf '%s\n' 'frontend/dist is missing; build the frontend first.' >&2; exit 1; }
    [[ -x "${FRONTEND_DIR}/node_modules/.bin/vite" ]] || { printf '%s\n' 'frontend dependencies are missing.' >&2; exit 1; }
    trap cleanup_partial_start ERR
    start_one api "${BACKEND_DIR}" env PHP_CLI_SERVER_WORKERS=1 php artisan serve --host=127.0.0.1 --port="${API_PORT}" --tries=1
    start_one queue "${BACKEND_DIR}" php artisan queue:work
    if [[ "${WITH_SCHEDULER}" == true ]]; then
      start_one scheduler "${BACKEND_DIR}" php artisan schedule:work
    fi
    start_one frontend "${FRONTEND_DIR}" ./node_modules/.bin/vite preview --host 127.0.0.1 --port "${FRONTEND_PORT}"
    trap - ERR
    ;;
  stop)
    stop_status=0
    stop_one frontend || stop_status=1
    stop_one scheduler || stop_status=1
    stop_one queue || stop_status=1
    stop_one api || stop_status=1
    exit "${stop_status}"
    ;;
esac
