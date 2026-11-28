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
use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertSame([$home->getKey(), $away->getKey(), $home->getKey(), $home->getKey()], $epochs->pluck('zone_id')->all());
        self::assertSame([$home->getAttribute('site_id'), $away->getAttribute('site_id'), $home->getAttribute('site_id'), $home->getAttribute('site_id')], $epochs->pluck('site_id')->all());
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
        self::assertSame($away->getKey(), Plant::query()->findOrFail($id)->getAttribute('zone_id'));

        $this->postJson("/api/orchid/plants/{$id}/repottings", ['worked_at' => '2026-11-28 10:02:00'])->assertCreated();
        self::assertSame([0, 0, 0, 0], $epochs->orderBy('version')->pluck('certain')->all());
    }

    public function test_existing_plants_have_no_backfill_and_late_first_record_is_unknown(): void
    {
        [$zone] = $this->zones();
        $plant = Plant::query()->create([
            'zone_id' => $zone->getKey(), 'user_id' => $zone->getAttribute('user_id'), 'category' => 'phalaenopsis', 'name' => '蘭',
        ]);
        $this->assertDatabaseEmpty('orchid_condition_epochs');
        $this->postJson("/api/orchid/plants/{$plant->getKey()}/repottings", [
            'worked_at' => '2026-11-27 09:00:00',
        ])->assertCreated();

        $this->assertDatabaseHas('orchid_condition_epochs', [
            'plant_id' => $plant->getKey(), 'version' => 1, 'certain' => false, 'pot_snapshot' => null,
        ]);
    }

    #[DataProvider('uncertainRepottingTimes')]
    public function test_first_repotting_outside_the_certain_interval_has_no_snapshot(string $registeredAt, string $workedAt): void
    {
        [$zone] = $this->zones();
        $plant = Plant::query()->create([
            'zone_id' => $zone->getKey(), 'user_id' => $zone->getAttribute('user_id'),
            'category' => 'phalaenopsis', 'name' => '蘭', 'pot_size' => '12 cm',
            'created_at' => Carbon::parse($registeredAt),
        ]);
        $this->assertDatabaseEmpty('orchid_condition_epochs');

        $this->postJson("/api/orchid/plants/{$plant->getKey()}/repottings", ['worked_at' => $workedAt])->assertCreated();

        $this->assertDatabaseHas('orchid_condition_epochs', [
            'plant_id' => $plant->getKey(), 'version' => 1, 'started_at' => $workedAt,
            'certain' => false, 'zone_id' => null, 'site_id' => null, 'pot_snapshot' => null,
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function uncertainRepottingTimes(): array
    {
        return [
            'late entry' => ['2026-11-27T01:00:00Z', '2026-11-27 23:00:00'],
            'before registration' => ['2026-11-27T23:00:00Z', '2026-11-28 07:59:59'],
            'future' => ['2026-11-27T23:00:00Z', '2026-11-28 10:10:01'],
        ];
    }

    public function test_repotting_locks_the_plant_before_inserting(): void
    {
        [$zone] = $this->zones();
        $id = $this->register($zone);
        DB::enableQueryLog();
        try {
            $this->postJson("/api/orchid/plants/{$id}/repottings", ['worked_at' => '2026-11-28 10:02:00'])->assertCreated();
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $sql = implode("\n", $queries);
        self::assertMatchesRegularExpression('/select [^\n]+ from `plants` [^\n]+ for update\n[\s\S]*?insert into `work_logs`/', $sql);
    }

    private function register(Zone $zone): int
    {
        $this->travelTo(Carbon::parse('2026-11-28T01:00:00Z'));
        $response = $this->postJson('/api/orchid/plants', [
            'zone_id' => $zone->getKey(), 'name' => '蘭', 'category' => 'phalaenopsis', 'pot_size' => '12 cm',
        ])->assertCreated();
        $this->travelTo(Carbon::parse('2026-11-28T01:10:00Z'));

        return $response->json('id');
    }

    private function move(int $plantId, Zone $zone, string $time): void
    {
        $this->postJson("/api/orchid/plants/{$plantId}/moves", [
            'zone_id' => $zone->getKey(), 'moved_at' => "2026-11-28 {$time}",
        ])->assertCreated();
    }

    private function zones(): array
    {
        $owner = UserFactory::new()->create();
        $this->actingAs($owner);
        $this->travelTo(Carbon::parse('2026-11-28T01:10:00Z'));

        return array_map(static function (string $name) use ($owner): Zone {
            $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => $name]);

            return Zone::query()->create([
                'user_id' => $owner->getKey(), 'site_id' => $site->getKey(), 'name' => $name,
                'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
            ]);
        }, ['窓辺', '屋外']);
    }
}
