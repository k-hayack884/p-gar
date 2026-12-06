<?php

namespace Tests\Feature\Orchid;

use Database\Factories\UserFactory;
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
        return array_map(fn ($url) => [$url], ['http://push.example.com/x', 'https://localhost/x', 'https://127.0.0.1/x', 'https://10.2.3.4/x', 'https://169.254.169.254/x', 'https://[::1]/x', 'https://metadata.google.internal/x', 'https://push.example.com/'.str_repeat('x', 2049)]);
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
}
