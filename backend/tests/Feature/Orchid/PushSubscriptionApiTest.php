<?php

namespace Tests\Feature\Orchid;

use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PushSubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/orchid/push/subscriptions';

    private const DATA = ['endpoint' => 'https://push.example.com/device', 'keys' => ['p256dh' => 'private-key-material', 'auth' => 'private-auth-material']];

    public function test_authentication_public_key_and_missing_configuration(): void
    {
        $this->postJson(self::URL, self::DATA)->assertUnauthorized();
        $this->getJson('/api/orchid/push/public-key')->assertUnauthorized();
        $this->deleteJson(self::URL.'/1')->assertUnauthorized();
        $this->actingAs(UserFactory::new()->create());
        config(['services.web_push.public_key' => null]);
        $this->getJson('/api/orchid/push/public-key')->assertStatus(503);
        config(['services.web_push.public_key' => 'configured-key']);
        $this->getJson('/api/orchid/push/public-key')->assertOk()->assertExactJson(['public_key' => 'configured-key']);
    }

    public function test_registration_update_transfer_and_scoped_deletion(): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $third = UserFactory::new()->create();
        $this->actingAs($owner);
        $first = $this->postJson(self::URL, self::DATA)->assertCreated()->assertJsonMissing(['endpoint' => self::DATA['endpoint']])->assertJsonMissing(['p256dh' => self::DATA['keys']['p256dh']]);
        $id = $first->json('id');
        $this->postJson(self::URL, self::DATA)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->actingAs($other);
        $wrong = self::DATA;
        $wrong['keys']['auth'] = 'wrong';
        $this->postJson(self::URL, $wrong)->assertStatus(409)->assertExactJson(['message' => 'This endpoint cannot be registered.']);
        $wrong = self::DATA;
        $wrong['keys']['p256dh'] = 'wrong';
        $this->postJson(self::URL, $wrong)->assertStatus(409)->assertExactJson(['message' => 'This endpoint cannot be registered.']);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'user_id' => $owner->id, 'active' => true]);
        $this->deleteJson(self::URL.'/'.$id)->assertNotFound();
        $secondId = $this->postJson(self::URL, self::DATA)->assertCreated()->json('id');
        $this->assertNotEquals($id, $secondId);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'user_id' => $owner->id, 'active' => false]);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $secondId, 'user_id' => $other->id, 'active' => true]);
        $this->actingAs($owner)->deleteJson(self::URL.'/'.$id)->assertOk();
        $this->deleteJson(self::URL.'/'.$secondId)->assertNotFound();
        $this->actingAs($third)->deleteJson(self::URL.'/'.$secondId)->assertNotFound();
        $this->assertDatabaseHas('push_subscriptions', ['id' => $secondId, 'active' => true]);
        $this->actingAs($other)->deleteJson(self::URL.'/'.$secondId)->assertOk();
        $this->deleteJson(self::URL.'/'.$secondId)->assertOk();
    }

    public function test_active_endpoint_has_a_database_uniqueness_constraint(): void
    {
        $indexes = DB::select("SHOW INDEX FROM push_subscriptions WHERE Column_name = 'endpoint_hash' AND Non_unique = 0");
        $this->assertNotEmpty($indexes);
    }

    #[DataProvider('badEndpoints')]
    public function test_invalid_endpoint_is_rejected(string $endpoint): void
    {
        $this->actingAs(UserFactory::new()->create())->postJson(self::URL, array_replace(self::DATA, ['endpoint' => $endpoint]))->assertUnprocessable();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public static function badEndpoints(): array
    {
        return array_map(fn ($url) => [$url], ['http://push.example.com/x', 'https://localhost/x', 'https://127.0.0.1/x', 'https://10.2.3.4/x', 'https://169.254.169.254/x', 'https://[::1]/x', 'https://metadata.google.internal/x', 'https://100.64.0.1/x', 'https://198.18.0.1/x', 'https://224.0.0.1/x', 'https://[64:ff9b::7f00:1]/x', 'https://[2002:7f00:1::]/x', 'https://localhost.localdomain/x', 'https://service.internal/x', 'https://instance-data.ec2.internal/x', 'https://device.home.arpa/x', 'https://user@push.example.com/x', 'https://push.example.com/x#fragment', 'https://push.example.com/'.str_repeat('x', 2049)]);
    }

    #[DataProvider('equivalentEndpoints')]
    public function test_equivalent_endpoints_cannot_bypass_ownership(string $variant): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $this->actingAs($owner);
        $id = $this->postJson(self::URL, self::DATA)->assertCreated()->json('id');
        $this->postJson(self::URL, array_replace(self::DATA, ['endpoint' => $variant]))->assertOk()->assertJsonPath('id', $id);
        $wrong = array_replace(self::DATA, ['endpoint' => $variant]);
        $wrong['keys']['auth'] = 'wrong';
        $this->actingAs($other)->postJson(self::URL, $wrong)->assertStatus(409);
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'user_id' => $owner->id, 'endpoint' => self::DATA['endpoint'], 'endpoint_hash' => hash('sha256', self::DATA['endpoint']), 'active' => true]);
        $this->postJson(self::URL, array_replace(self::DATA, ['endpoint' => $variant]))->assertCreated();
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'active' => false, 'endpoint_hash' => null]);
        $this->assertDatabaseHas('push_subscriptions', ['user_id' => $other->id, 'endpoint' => self::DATA['endpoint'], 'active' => true]);
    }

    public static function equivalentEndpoints(): array
    {
        return [['HTTPS://push.example.com/device'], ['https://PUSH.EXAMPLE.COM/device'], ['https://push.example.com./device'], ['https://push.example.com:443/device']];
    }

    public function test_encoded_path_stays_distinct_and_response_types_are_consistent(): void
    {
        $this->actingAs(UserFactory::new()->create());
        $created = $this->postJson(self::URL, self::DATA)->assertCreated();
        $id = $created->json('id');
        $this->assertSame(true, $created->json('active'));
        $this->assertMatchesRegularExpression('/(?:Z|[+-]\\d{2}:\\d{2})$/', $created->json('created_at'));
        $updated = $this->postJson(self::URL, self::DATA)->assertOk();
        $this->assertSame(true, $updated->json('active'));
        $this->assertMatchesRegularExpression('/(?:Z|[+-]\\d{2}:\\d{2})$/', $updated->json('created_at'));
        $this->postJson(self::URL, array_replace(self::DATA, ['endpoint' => 'https://push.example.com/%64evice']))->assertCreated();
        $deleted = $this->deleteJson(self::URL.'/'.$id)->assertOk();
        $this->assertSame(false, $deleted->json('active'));
        $this->assertMatchesRegularExpression('/(?:Z|[+-]\\d{2}:\\d{2})$/', $deleted->json('created_at'));
        $this->assertDatabaseHas('push_subscriptions', ['id' => $id, 'endpoint_hash' => null]);
        $this->assertNotEquals($id, $this->postJson(self::URL, self::DATA)->assertCreated()->json('id'));
        $this->deleteJson(self::URL.'/999999999999999999999999999999')->assertNotFound();
    }

    public function test_normalization_preserves_path_query_and_nondefault_port(): void
    {
        $this->actingAs(UserFactory::new()->create());
        $endpoint = 'HTTPS://PUSH.EXAMPLE.COM.:8443/%64evice?A=%64&b=2';
        $this->postJson(self::URL, array_replace(self::DATA, ['endpoint' => $endpoint]))->assertCreated();
        $normalized = 'https://push.example.com:8443/%64evice?A=%64&b=2';
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => $normalized, 'endpoint_hash' => hash('sha256', $normalized)]);
    }

    public function test_missing_keys_and_no_key_logging(): void
    {
        Log::spy();
        $this->actingAs(UserFactory::new()->create());
        $this->postJson(self::URL, ['endpoint' => self::DATA['endpoint']])->assertUnprocessable();
        $this->postJson(self::URL, ['endpoint' => self::DATA['endpoint'], 'keys' => ['p256dh' => 'test-key']])->assertUnprocessable();
        $this->postJson(self::URL, ['endpoint' => self::DATA['endpoint'], 'keys' => ['auth' => 'test-auth']])->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertCreated();
        $this->actingAs(UserFactory::new()->create());
        $wrong = self::DATA;
        $wrong['keys']['auth'] = 'wrong';
        $this->postJson(self::URL, $wrong)->assertStatus(409);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_database_error_does_not_log_subscription_secrets_to_php_error_log(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'push-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $this->actingAs(UserFactory::new()->create());
            $exception = new QueryException('mysql', 'insert into push_subscriptions values (?)', [self::DATA['endpoint']], new \Exception(self::DATA['keys']['auth'].' '.self::DATA['keys']['p256dh']));
            DB::shouldReceive('transaction')->once()->andThrow($exception);
            $this->postJson(self::URL, self::DATA)->assertStatus(503);
            $log = file_get_contents($logFile);
            foreach ([self::DATA['endpoint'], self::DATA['keys']['auth'], self::DATA['keys']['p256dh']] as $secret) {
                $this->assertStringNotContainsString($secret, $log);
            }
        } finally {
            ini_set('error_log', $previous);
            unlink($logFile);
        }
    }
}
