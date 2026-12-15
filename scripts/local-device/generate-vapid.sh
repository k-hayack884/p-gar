#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
BACKEND_DIR="${REPO_ROOT}/backend"
ENV_FILE="${BACKEND_DIR}/.env"

if [[ ! -f "${ENV_FILE}" ]]; then
  printf '%s\n' 'backend/.env is missing; copy backend/.env.example first.' >&2
  exit 1
fi
if [[ -z "${WEB_PUSH_SUBJECT:-}" || "${WEB_PUSH_SUBJECT}" != mailto:* ]]; then
  printf '%s\n' 'Set WEB_PUSH_SUBJECT to a mailto: contact before running this script.' >&2
  exit 1
fi

cd "${BACKEND_DIR}"
# shellcheck disable=SC2016
php -r '
require "vendor/autoload.php";

try {
    $path = $argv[1];
    $subject = $argv[2];
    $temporary = null;
    $handle = fopen($path, "r");
    if ($handle === false || ! flock($handle, LOCK_EX)) {
        throw new RuntimeException();
    }
    $contents = stream_get_contents($handle);
    if (! is_string($contents)) {
        throw new RuntimeException();
    }

    $names = ["WEB_PUSH_PUBLIC_KEY", "WEB_PUSH_PRIVATE_KEY", "WEB_PUSH_SUBJECT"];
    foreach ($names as $name) {
        if (preg_match_all("/^".preg_quote($name, "/")."=(.*)$/m", $contents, $matches) > 1) {
            throw new RuntimeException();
        }
        if (isset($matches[1][0]) && trim($matches[1][0], " \t\"\x27") !== "") {
            throw new RuntimeException();
        }
    }

    $keys = Minishlink\WebPush\VAPID::createVapidKeys();
    $values = [
        "WEB_PUSH_PUBLIC_KEY" => $keys["publicKey"],
        "WEB_PUSH_PRIVATE_KEY" => $keys["privateKey"],
        "WEB_PUSH_SUBJECT" => $subject,
    ];
    foreach ($values as $name => $value) {
        $pattern = "/^".preg_quote($name, "/")."=.*$/m";
        if (preg_match($pattern, $contents)) {
            $contents = preg_replace($pattern, $name."=".$value, $contents, 1);
        } else {
            $contents = rtrim($contents, "\r\n")."\n".$name."=".$value."\n";
        }
    }

    $temporary = tempnam(dirname($path), ".env-local-device-");
    if ($temporary === false || file_put_contents($temporary, $contents, LOCK_EX) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
        throw new RuntimeException();
    }
    $temporary = null;
    flock($handle, LOCK_UN);
    fclose($handle);
    fwrite(STDOUT, "WEB_PUSH_KEYS_CONFIGURED\n");
} catch (Throwable $exception) {
    if (is_string($temporary) && is_file($temporary)) {
        @unlink($temporary);
    }
    if (isset($handle) && is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    fwrite(STDERR, "VAPID_CONFIGURATION_FAILED\n");
    exit(1);
}
' "${ENV_FILE}" "${WEB_PUSH_SUBJECT}"
