<?php

namespace Tests\Feature\Orchid;

use App\Http\Controllers\Orchid\MoveController;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlantMoveApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Zone $zone;

    private Plant $plant;

    protected function setUp(): void
    {
        parent::setUp();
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
        return '/test/orchid/plants/'.($plantId ?? $this->plant->id).'/moves';
    }

    public function test_move_saves_history_time_and_current_location(): void
    {
        $destination = $this->zoneFor($this->owner);
        $data = ['zone_id' => $destination->id, 'moved_at' => '2026-11-23 10:10:00'];

        $this->postJson($this->endpoint(), $data)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->id] + $data);
        $this->assertSame($destination->id, $this->plant->refresh()->zone_id);
    }

    public function test_move_rejects_another_users_plant_or_zone_and_a_missing_zone(): void
    {
        $other = UserFactory::new()->create();
        $otherZone = $this->zoneFor($other);
        $otherPlant = Plant::query()->create([
            'user_id' => $other->id, 'zone_id' => $otherZone->id, 'name' => '蘭', 'category' => 'unidentified',
        ]);
        $time = ['moved_at' => '2026-11-23 10:10:00'];
        $this->postJson($this->endpoint($otherPlant->id), ['zone_id' => $this->zone->id] + $time)->assertNotFound();
        $this->postJson($this->endpoint(), ['zone_id' => $otherZone->id] + $time)->assertNotFound();
        $this->postJson($this->endpoint(), ['zone_id' => 999999] + $time)->assertNotFound();
        $this->assertDatabaseEmpty('moves');
    }

    public function test_move_rolls_back_history_when_the_location_update_throws(): void
    {
        $destination = $this->zoneFor($this->owner);
        Plant::updated(static fn () => throw new \RuntimeException('Simulated location update failure'));

        $this->postJson($this->endpoint(), [
            'zone_id' => $destination->id, 'moved_at' => '2026-11-23 10:10:00',
        ])->assertInternalServerError();

        $this->assertDatabaseEmpty('moves');
        $this->assertSame($this->zone->id, $this->plant->refresh()->zone_id);
    }
}
