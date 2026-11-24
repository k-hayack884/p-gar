<?php

namespace Tests\Feature\Orchid;

use App\Http\Controllers\Orchid\MoveController;
use App\Http\Controllers\Orchid\ObservationController;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ObservationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Zone $zone;

    private Plant $plant;

    protected function setUp(): void
    {
        parent::setUp();
        Route::post('/test/orchid/plants/{plantId}/observations', [ObservationController::class, 'store'])->middleware('auth:sanctum');
        Route::post('/test/orchid/plants/{plantId}/moves', [MoveController::class, 'store'])->middleware('auth:sanctum');
        $this->owner = UserFactory::new()->create();
        $this->zone = $this->zoneFor($this->owner);
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->id,
            'zone_id' => $this->zone->id,
            'name' => '蘭',
            'category' => 'unidentified',
        ]);
        $this->actingAs($this->owner);
    }

    private function zoneFor(User $owner): Zone
    {
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);

        return Zone::query()->create([
            'user_id' => $owner->id,
            'site_id' => $site->id,
            'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
    }

    private function endpoint(?int $plantId = null): string
    {
        return '/test/orchid/plants/'.($plantId ?? $this->plant->id).'/observations';
    }

    public function test_observations_are_optional_and_store_only_the_supplied_details(): void
    {
        $this->assertDatabaseHas('plants', ['id' => $this->plant->id]);
        $this->assertDatabaseEmpty('observations');
        $this->postJson('/test/orchid/plants/'.$this->plant->id.'/moves', [
            'zone_id' => $this->zoneFor($this->owner)->id,
            'moved_at' => '2026-11-23 10:00:00',
        ])->assertCreated();
        $this->assertDatabaseEmpty('observations');

        $data = ['observed_at' => '2026-11-23 10:15:00', 'new_growth' => '新根が見えた'];
        $this->postJson($this->endpoint(), $data)->assertCreated();
        $this->assertDatabaseHas('observations', ['plant_id' => $this->plant->id, 'pot_dryness' => null] + $data);
        $this->assertDatabaseEmpty('work_logs');
    }

    public function test_observation_requires_at_least_one_nonempty_detail(): void
    {
        $this->postJson($this->endpoint(), [
            'observed_at' => '2026-11-23 10:15:00',
            'new_growth' => '  ',
            'flowering' => '',
            'medium_degradation' => null,
        ])->assertUnprocessable();

        $this->assertDatabaseEmpty('observations');
    }

    public static function observationDetails(): array
    {
        return [
            'pot dryness' => ['pot_dryness'],
            'new growth' => ['new_growth'],
            'flowering' => ['flowering'],
            'medium degradation' => ['medium_degradation'],
        ];
    }

    #[DataProvider('observationDetails')]
    public function test_observation_limits_details_to_500_characters(string $field): void
    {
        $time = ['observed_at' => '2026-11-23 10:15:00'];
        $this->postJson($this->endpoint(), $time + [$field => str_repeat('蘭', 500)])->assertCreated();
        $this->postJson($this->endpoint(), $time + [$field => str_repeat('蘭', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('observations', 1);
    }

    public function test_observation_rejects_another_users_plant(): void
    {
        $this->actingAs(UserFactory::new()->create())->postJson($this->endpoint(), [
            'observed_at' => '2026-11-23 10:15:00',
            'pot_dryness' => '乾いた',
        ])->assertNotFound();

        $this->assertDatabaseEmpty('observations');
    }
}
