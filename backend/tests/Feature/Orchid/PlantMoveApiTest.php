<?php

namespace Tests\Feature\Orchid;

use App\Http\Controllers\Orchid\MoveController;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
        $this->travelTo(Carbon::parse('2026-11-24 03:00:00', 'UTC'));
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
        $data = ['zone_id' => $destination->id, 'moved_at' => '2026-11-24 13:10:00'];

        $this->travelTo(Carbon::parse('2026-11-24 13:10:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), $data)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->id] + $data);
        $this->assertSame($destination->id, $this->plant->refresh()->zone_id);
    }

    public function test_move_before_registration_is_recorded_without_changing_location(): void
    {
        $destination = $this->zoneFor($this->owner);
        $data = ['zone_id' => $destination->getKey(), 'moved_at' => '2026-11-20 09:00:00'];

        $this->postJson($this->endpoint(), $data)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $data);
        $this->assertSame($this->zone->getKey(), $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_move_at_registration_time_updates_current_location(): void
    {
        $destination = $this->zoneFor($this->owner);
        $data = ['zone_id' => $destination->getKey(), 'moved_at' => '2026-11-24 12:00:00'];

        $this->postJson($this->endpoint(), $data)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $data);
        $this->assertSame($destination->getKey(), $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_move_times_are_compared_in_japan_time_across_the_utc_date_boundary(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 23:30:00', 'UTC'));
        $this->plant = $this->plant->replicate();
        $this->plant->saveOrFail();
        $before = ['zone_id' => $this->zoneFor($this->owner)->getKey(), 'moved_at' => '2026-11-24 08:00:00'];
        $after = ['zone_id' => $this->zoneFor($this->owner)->getKey(), 'moved_at' => '2026-11-24 09:00:00'];

        $this->travelTo(Carbon::parse('2026-11-24 09:00:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), $before)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $before);
        $this->assertSame($this->zone->getKey(), $this->plant->refresh()->getAttribute('zone_id'));

        $this->postJson($this->endpoint(), $after)->assertCreated();
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $after);
        $this->assertSame($after['zone_id'], $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_backdated_move_is_recorded_without_replacing_the_latest_location(): void
    {
        $latest = ['zone_id' => $this->zoneFor($this->owner)->getKey(), 'moved_at' => '2026-11-24 13:00:00'];
        $earlier = ['zone_id' => $this->zoneFor($this->owner)->getKey(), 'moved_at' => '2026-11-24 12:30:00'];

        $this->travelTo(Carbon::parse('2026-11-24 13:00:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), $latest)->assertCreated();
        $this->postJson($this->endpoint(), $earlier)->assertCreated();

        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $latest);
        $this->assertDatabaseHas('moves', ['plant_id' => $this->plant->getKey()] + $earlier);
        $this->assertSame($latest['zone_id'], $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_last_registered_move_wins_when_times_are_equal(): void
    {
        $time = ['moved_at' => '2026-11-24 13:00:00'];
        $first = $this->zoneFor($this->owner);
        $second = $this->zoneFor($this->owner);

        $this->travelTo(Carbon::parse('2026-11-24 13:00:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), ['zone_id' => $first->getKey()] + $time)->assertCreated();
        $this->postJson($this->endpoint(), ['zone_id' => $second->getKey()] + $time)->assertCreated();

        $this->assertDatabaseCount('moves', 2);
        $this->assertSame($second->getKey(), $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_duplicate_move_does_not_change_history_or_current_location(): void
    {
        $firstZone = $this->zoneFor($this->owner)->getKey();
        $secondZone = $this->zoneFor($this->owner)->getKey();
        $first = ['zone_id' => $firstZone, 'moved_at' => '2026-11-24 13:00:00'];
        $later = ['zone_id' => $firstZone, 'moved_at' => '2026-11-24 14:00:00'];
        $otherDestination = ['zone_id' => $secondZone, 'moved_at' => $later['moved_at']];
        $plantId = $this->plant->getKey();

        $this->travelTo(Carbon::parse('2026-11-24 14:00:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), $first)->assertCreated();
        $this->postJson($this->endpoint(), $later)->assertCreated();
        $this->postJson($this->endpoint(), $otherDestination)->assertCreated();
        $this->postJson($this->endpoint(), $later)->assertConflict();

        $this->assertDatabaseCount('moves', 3);
        $this->assertDatabaseHas('moves', ['plant_id' => $plantId] + $first);
        $this->assertDatabaseHas('moves', ['plant_id' => $plantId] + $later);
        $this->assertDatabaseHas('moves', ['plant_id' => $plantId] + $otherDestination);
        $this->assertSame($secondZone, $this->plant->refresh()->getAttribute('zone_id'));
    }

    public function test_move_rejects_another_users_plant_or_zone_and_a_missing_zone(): void
    {
        $other = UserFactory::new()->create();
        $otherZone = $this->zoneFor($other);
        $otherPlant = Plant::query()->create([
            'user_id' => $other->id, 'zone_id' => $otherZone->id, 'name' => '蘭', 'category' => 'unidentified',
        ]);
        $time = ['moved_at' => '2026-11-24 13:10:00'];
        $this->postJson($this->endpoint($otherPlant->id), ['zone_id' => $this->zone->id] + $time)->assertNotFound();
        $this->postJson($this->endpoint(), ['zone_id' => $otherZone->id] + $time)->assertNotFound();
        $this->postJson($this->endpoint(), ['zone_id' => 999999] + $time)->assertNotFound();
        $this->assertDatabaseEmpty('moves');
    }

    public function test_move_rolls_back_history_when_the_location_update_throws(): void
    {
        $destination = $this->zoneFor($this->owner);
        Plant::updated(static fn () => throw new \RuntimeException('Simulated location update failure'));

        $this->travelTo(Carbon::parse('2026-11-24 13:10:00', 'Asia/Tokyo'));
        $this->postJson($this->endpoint(), [
            'zone_id' => $destination->id, 'moved_at' => '2026-11-24 13:10:00',
        ])->assertInternalServerError();

        $this->assertDatabaseEmpty('moves');
        $this->assertSame($this->zone->id, $this->plant->refresh()->zone_id);
    }
}
