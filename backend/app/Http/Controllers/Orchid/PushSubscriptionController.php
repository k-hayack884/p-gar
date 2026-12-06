<?php

namespace App\Http\Controllers\Orchid;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

                return response()->json($row, $status);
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

        return response()->json(['active' => false]);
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
        $host = strtolower(rtrim(trim($url['host'] ?? '', '[]'), '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || $host === 'metadata.google.internal') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host);
    }
}
