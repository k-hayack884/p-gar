<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConditionEpochTest extends TestCase
{
    use RefreshDatabase;

    public function test_return_move_and_same_pot_repotting_create_new_snapshots(): void
    {
        [$home, $away] = $this->zones();
        $id = $this->register($home);
        $this->move($id, $away, '10:01:00');
        $this->move($id, $home, '10:02:00');

        $uuid = (string) Str::uuid();
        $url = "/api/orchid/plants/{$id}/repottings";
        $this->postJson($url, ['worked_at' => '2026-11-28T01:03:00Z', 'client_uuid' => $uuid])->assertCreated();
        $this->postJson($url, ['worked_at' => '2026-11-28T01:03:00Z', 'client_uuid' => $uuid])->assertOk();

        $epochs = DB::table('orchid_condition_epochs')->where('plant_id', $id)->orderBy('version')->get();
        self::assertSame([1, 2, 3, 4], $epochs->pluck('version')->all());
        self::assertSame([$home->id, $away->id, $home->id, $home->id], $epochs->pluck('zone_id')->all());
        self::assertSame([$home->site_id, $away->site_id, $home->site_id, $home->site_id], $epochs->pluck('site_id')->all());
        self::assertSame([1, 1, 1, 1], $epochs->pluck('certain')->all());
        self::assertSame('2026-11-28 10:03:00', $epochs[3]->started_at);
        self::assertSame('12 cm', json_decode($epochs[3]->pot_snapshot, true)['pot_size']);
    }

    public function test_retroactive_boundary_invalidates_only_the_split_interval_and_ties_are_unknown(): void
    {
        [$home, $away] = $this->zones();
        $id = $this->register($home);
        $this->move($id, $away, '10:02:00');
        $this->move($id, $home, '10:01:00');

        $epochs = DB::table('orchid_condition_epochs')->where('plant_id', $id);
        self::assertSame([0, 0, 1], (clone $epochs)->orderBy('started_at')->pluck('certain')->all());
        self::assertNull((clone $epochs)->where('version', 3)->value('pot_snapshot'));
        self::assertSame($away->id, Plant::findOrFail($id)->zone_id);

        $this->postJson("/api/orchid/plants/{$id}/repottings", ['worked_at' => '2026-11-28 10:02:00'])->assertCreated();
        self::assertSame([0, 0, 0, 0], $epochs->orderBy('version')->pluck('certain')->all());
    }

    public function test_existing_plants_have_no_backfill_and_late_first_record_is_unknown(): void
    {
        [$zone] = $this->zones();
        $plant = Plant::query()->create([
            'zone_id' => $zone->id, 'user_id' => $zone->user_id, 'category' => 'phalaenopsis', 'name' => '蘭',
        ]);
        $this->assertDatabaseEmpty('orchid_condition_epochs');
        $this->postJson("/api/orchid/plants/{$plant->id}/repottings", [
            'worked_at' => '2026-11-27 09:00:00',
        ])->assertCreated();

        $this->assertDatabaseHas('orchid_condition_epochs', [
            'plant_id' => $plant->id, 'version' => 1, 'certain' => false, 'pot_snapshot' => null,
        ]);
    }

    private function register(Zone $zone): int
    {
        $this->travelTo(Carbon::parse('2026-11-28T01:00:00Z'));
        $response = $this->postJson('/api/orchid/plants', [
            'zone_id' => $zone->id, 'name' => '蘭', 'category' => 'phalaenopsis', 'pot_size' => '12 cm',
        ])->assertCreated();
        $this->travelTo(Carbon::parse('2026-11-28T01:10:00Z'));

        return $response->json('id');
    }

    private function move(int $plantId, Zone $zone, string $time): void
    {
        $this->postJson("/api/orchid/plants/{$plantId}/moves", [
            'zone_id' => $zone->id, 'moved_at' => "2026-11-28 {$time}",
        ])->assertCreated();
    }

    private function zones(): array
    {
        $owner = UserFactory::new()->create();
        $this->actingAs($owner);
        $this->travelTo(Carbon::parse('2026-11-28T01:10:00Z'));

        return array_map(static function (string $name) use ($owner): Zone {
            $site = Site::query()->create(['user_id' => $owner->id, 'name' => $name]);

            return Zone::query()->create([
                'user_id' => $owner->id, 'site_id' => $site->id, 'name' => $name,
                'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
            ]);
        }, ['窓辺', '屋外']);
    }
}
