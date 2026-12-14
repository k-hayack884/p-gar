<?php

namespace App\Http\Controllers\Orchid;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PushSubscriptionController extends Controller
{
    public function publicKey(): JsonResponse
    {
        $key = config('services.web_push.public_key');
        if (! is_string($key) || $key === '') {
            return response()->json(['message' => 'Public key is unavailable.'], 503);
        }

        return response()->json(['public_key' => $key]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! $this->validEndpoint($value)) {
                    $fail('The endpoint is invalid.');
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);
        $data['endpoint'] = $this->normalizeEndpoint($data['endpoint']);
        $userId = (int) $request->user()->getAuthIdentifier();
        $hash = hash('sha256', $data['endpoint']);
        try {
            return DB::transaction(function () use ($data, $userId, $hash): JsonResponse {
                $existing = DB::table('push_subscriptions')->where('endpoint_hash', $hash)->lockForUpdate()->first();
                if ($existing && (int) $existing->user_id !== $userId) {
                    $keyMatches = hash_equals($existing->p256dh, $data['keys']['p256dh']);
                    $authMatches = hash_equals($existing->auth, $data['keys']['auth']);
                    if (! ($keyMatches && $authMatches)) {
                        return response()->json(['message' => 'This endpoint cannot be registered.'], 409);
                    }
                    DB::table('push_subscriptions')->where('id', $existing->id)->update(['active' => false, 'endpoint_hash' => null, 'updated_at' => now()]);
                    $existing = null;
                }
                $values = ['endpoint' => $data['endpoint'], 'endpoint_hash' => $hash, 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'], 'active' => true, 'updated_at' => now()];
                if ($existing) {
                    DB::table('push_subscriptions')->where('id', $existing->id)->update($values);
                    $id = $existing->id;
                    $status = 200;
                } else {
                    $id = DB::table('push_subscriptions')->insertGetId($values + ['user_id' => $userId, 'created_at' => now()]);
                    $status = 201;
                }
                $row = DB::table('push_subscriptions')->where('id', $id)->first(['id', 'active', 'created_at']);

                return response()->json(['id' => $row->id, 'active' => (bool) $row->active, 'created_at' => Carbon::parse($row->created_at, config('app.timezone'))->toIso8601String()], $status);
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                return response()->json(['message' => 'This endpoint cannot be registered.'], 409);
            }

            return response()->json(['message' => 'Subscription service is unavailable.'], 503);
        }
    }

    public function destroy(Request $request, int $subscriptionId): JsonResponse
    {
        $updated = DB::table('push_subscriptions')->where('id', $subscriptionId)->where('user_id', $request->user()->getAuthIdentifier())->update(['active' => false, 'endpoint_hash' => null, 'updated_at' => now()]);
        if (! $updated && ! DB::table('push_subscriptions')->where('id', $subscriptionId)->where('user_id', $request->user()->getAuthIdentifier())->exists()) {
            abort(404);
        }

        $row = DB::table('push_subscriptions')->where('id', $subscriptionId)->where('user_id', $request->user()->getAuthIdentifier())->first(['id', 'created_at']);

        return response()->json(['id' => $row->id, 'active' => false, 'created_at' => Carbon::parse($row->created_at, config('app.timezone'))->toIso8601String()]);
    }

    private function normalizeEndpoint(string $endpoint): string
    {
        $url = parse_url($endpoint);
        $host = strtolower(rtrim($url['host'], '.'));
        $port = isset($url['port']) && $url['port'] !== 443 ? ':'.$url['port'] : '';

        $suffix = ($url['path'] ?? '') ?: '/';
        $suffix .= array_key_exists('query', $url) ? '?'.$url['query'] : '';
        $suffix = preg_replace_callback('/%[0-9a-f]{2}/i', fn ($match) => strtoupper($match[0]), $suffix);

        return strtolower($url['scheme']).'://'.$host.$port.$suffix;
    }

    private function validEndpoint(string $endpoint): bool
    {
        if (! filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return false;
        }
        $url = parse_url($endpoint);
        if (! is_array($url) || strtolower($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            return false;
        }
        $path = $url['path'] ?? '';
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) || (array_key_exists('query', $url) && $url['query'] === '')) {
            return false;
        }
        $suffix = $path.'?'.($url['query'] ?? '');
        if (! preg_match("#\\A(?:[A-Za-z0-9._~!\\$&'()*+,;=:@/?-]|%[0-9A-Fa-f]{2})*+\\z#", $suffix)) {
            return false;
        }
        preg_match_all('/%([0-9a-f]{2})/i', $suffix, $escapes);
        foreach ($escapes[1] as $hex) {
            if (preg_match('/^[A-Za-z0-9._~-]$/D', chr(hexdec($hex)))) {
                return false;
            }
        }
        if (str_starts_with($url['host'] ?? '', '[')) {
            return false;
        }
        $host = strtolower(rtrim(trim($url['host'] ?? '', '[]'), '.'));
        if ($host === '' || $host === 'localhost' || $host === 'localhost.localdomain' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || $host === 'internal' || str_ends_with($host, '.internal') || $host === 'home.arpa' || str_ends_with($host, '.home.arpa')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            foreach (['100.64.0.0/10', '198.18.0.0/15', '224.0.0.0/4'] as $network) {
                if ($this->inNetwork($host, $network)) {
                    return false;
                }
            }

            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host);
    }

    private function inNetwork(string $address, string $network): bool
    {
        [$base, $prefix] = explode('/', $network);
        $ip = inet_pton($address);
        $subnet = inet_pton($base);
        if ($ip === false || $subnet === false || strlen($ip) !== strlen($subnet)) {
            return false;
        }
        $bits = (int) $prefix;
        $bytes = intdiv($bits, 8);
        $remaining = $bits % 8;

        return substr($ip, 0, $bytes) === substr($subnet, 0, $bytes)
            && ($remaining === 0 || (ord($ip[$bytes]) & (0xFF << (8 - $remaining))) === (ord($subnet[$bytes]) & (0xFF << (8 - $remaining))));
    }
}
