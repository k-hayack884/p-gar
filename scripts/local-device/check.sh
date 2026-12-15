#!/usr/bin/env bash
set -euo pipefail

if [[ "$#" -ne 1 ]]; then
  printf 'Usage: %s https://<host>\n' "$0" >&2
  exit 2
fi

BASE_URL="${1%/}"
if [[ "${BASE_URL}" != https://* ]]; then
  printf '%s\n' 'The URL must use HTTPS.' >&2
  exit 2
fi
if [[ -n "${LOCAL_DEVICE_EMAIL:-}" && -z "${LOCAL_DEVICE_PASSWORD:-}" ]] ||
   [[ -z "${LOCAL_DEVICE_EMAIL:-}" && -n "${LOCAL_DEVICE_PASSWORD:-}" ]]; then
  printf '%s\n' 'Set both LOCAL_DEVICE_EMAIL and LOCAL_DEVICE_PASSWORD, or leave both unset.' >&2
  exit 2
fi
export BASE_URL
COOKIE_JAR=''

check_http_status() {
  local path="$1" status="$2" expected="$3"
  if [[ "${status}" == "${expected}" ]]; then
    printf 'PASS %s (HTTP %s)\n' "${path}" "${status}"
    return 0
  fi
  printf 'FAIL %s (HTTP %s; expected %s)\n' "${path}" "${status}" "${expected}"
  return 1
}

health_status="$(curl --silent --show-error --header 'Accept: application/json' --output /dev/null --write-out '%{http_code}' "${BASE_URL}/api/auth/me")" || {
  printf '%s\n' 'FAIL /api/auth/me (request failed)'
  exit 1
}
check_http_status /api/auth/me "${health_status}" 401

public_key_status="$(curl --silent --show-error --header 'Accept: application/json' --output /dev/null --write-out '%{http_code}' "${BASE_URL}/api/orchid/push/public-key")" || {
  printf '%s\n' 'FAIL /api/orchid/push/public-key (request failed)'
  exit 1
}

if [[ "${public_key_status}" != 401 ]]; then
  printf 'FAIL /api/orchid/push/public-key (HTTP %s; expected unauthenticated HTTP 401)\n' "${public_key_status}"
  exit 1
fi
printf '%s\n' 'PASS /api/orchid/push/public-key (HTTP 401; authenticated route is reachable)'

if [[ -z "${LOCAL_DEVICE_EMAIL:-}" ]]; then
  exit 0
fi

umask 077
COOKIE_JAR="$(mktemp "${TMPDIR:-/tmp}/p-gar-local-device-cookie.XXXXXX")"
cleanup_cookie_jar() {
  if [[ -n "${COOKIE_JAR}" && -f "${COOKIE_JAR}" ]]; then
    : > "${COOKIE_JAR}"
  fi
}
trap cleanup_cookie_jar EXIT

csrf_status="$(curl --silent --show-error --cookie-jar "${COOKIE_JAR}" --cookie "${COOKIE_JAR}" --output /dev/null --write-out '%{http_code}' "${BASE_URL}/sanctum/csrf-cookie")" || {
  printf '%s\n' 'FAIL /sanctum/csrf-cookie (request failed)' >&2
  exit 1
}
if [[ "${csrf_status}" != 204 && "${csrf_status}" != 200 ]]; then
  printf 'FAIL /sanctum/csrf-cookie (HTTP %s)\n' "${csrf_status}" >&2
  exit 1
fi

csrf_encoded="$(awk '$6 == "XSRF-TOKEN" { print $7; exit }' "${COOKIE_JAR}")"
if [[ -z "${csrf_encoded}" ]]; then
  printf '%s\n' 'FAIL /sanctum/csrf-cookie (missing CSRF cookie)' >&2
  exit 1
fi
csrf_token="$(python3 -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.stdin.read()), end="")' <<< "${csrf_encoded}")"

login_status="$(
  python3 -c 'import os; from urllib.parse import urlencode; print(urlencode({"email": os.environ["LOCAL_DEVICE_EMAIL"], "password": os.environ["LOCAL_DEVICE_PASSWORD"]}), end="")' |
    curl --silent --show-error --cookie-jar "${COOKIE_JAR}" --cookie "${COOKIE_JAR}" --data @- --output /dev/null --write-out '%{http_code}' --config <(
      CSRF_TOKEN="${csrf_token}" python3 - <<'PY'
import json
import os

base = os.environ["BASE_URL"]
headers = [
    "Accept: application/json",
    "Origin: " + base,
    "Referer: " + base + "/",
    "X-XSRF-TOKEN: " + os.environ["CSRF_TOKEN"],
]
print("url = " + json.dumps(base + "/api/auth/login"))
print('request = "POST"')
for header in headers:
    print("header = " + json.dumps(header))
PY
    )
)"
if [[ "${login_status}" != 200 ]]; then
  printf 'FAIL /api/auth/login (HTTP %s)\n' "${login_status}" >&2
  exit 1
fi

authenticated_status="$(curl --silent --show-error --cookie "${COOKIE_JAR}" --header "Origin: ${BASE_URL}" --header "Referer: ${BASE_URL}/" --output /dev/null --write-out '%{http_code}' "${BASE_URL}/api/orchid/push/public-key")" || {
  printf '%s\n' 'FAIL authenticated /api/orchid/push/public-key (request failed)'
  exit 1
}
check_http_status /api/orchid/push/public-key "${authenticated_status}" 200
