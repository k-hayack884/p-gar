<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CareProposalsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/orchid/care-proposals';

    public function test_authentication_empty_result_and_jst_boundary(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $this->travelTo(Carbon::parse('2026-05-31 15:00:00', 'UTC'));
        $this->actingAs(UserFactory::new()->create())->getJson(self::ENDPOINT)
            ->assertOk()->assertExactJson(['as_of' => '2026-06-01T00:00:00+09:00', 'items' => []]);
    }

    public function test_owners_plants_zones_and_destinations_are_isolated(): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $outdoors = $this->zone($owner, 'outdoor_shade');
        $indoors = $this->zone($owner, 'indoor', $outdoors->site_id);
        $foreign = $this->zone($other, 'indoor', $outdoors->site_id);
        $plant = $this->plant($owner, $outdoors);
        $unplaced = $this->plant($owner, $foreign);
        $this->plant($other, $foreign);
        $this->plant($owner, $outdoors, 'tomato');
        $this->travelTo(Carbon::parse('2026-06-01 00:30:00', 'Asia/Tokyo'));
        $this->forecast($outdoors, '2026-06-01T01:00');

        $this->actingAs($owner)->getJson(self::ENDPOINT)->assertOk()->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.plant.id', $plant->id)
            ->assertJsonPath('items.0.zone.environment', 'outdoor_shade')
            ->assertJsonPath('items.0.proposals.movement.destination_candidates.0.id', $indoors->id)
            ->assertJsonCount(1, 'items.0.proposals.movement.destination_candidates')
            ->assertJsonPath('items.1.plant.id', $unplaced->id)
            ->assertJsonPath('items.1.zone', null);
    }

    public function test_list_is_read_only_and_preserves_individual_proposal_values(): void
    {
        $owner = UserFactory::new()->create();
        $zone = $this->zone($owner, 'outdoor_shade');
        $this->zone($owner, 'indoor', $zone->site_id);
        $plant = $this->plant($owner, $zone);
        $this->travelTo(Carbon::parse('2026-05-31 15:30:00', 'UTC'));
        $this->forecast($zone, '2026-06-01T01:00');
        $this->observe($plant, '2026-06-01 00:10:00');
        $this->actingAs($owner);

        $before = $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('items.0.proposals.movement.calculated_at', null)
            ->assertJsonPath('items.0.proposals.watering.next_check_on', null);
        foreach (['watering', 'fertilizing', 'repotting', 'movement'] as $kind) {
            $this->assertDatabaseEmpty("orchid_{$kind}_proposals");
        }

        $singles = [];
        foreach (['watering', 'fertilizing', 'repotting', 'movement'] as $kind) {
            $singles[$kind] = $this->getJson("/api/orchid/plants/{$plant->id}/{$kind}-proposal")->assertOk()->json();
        }
        $after = $this->getJson(self::ENDPOINT)->assertOk();
        foreach ($singles as $kind => $single) {
            $list = $after->json("items.0.proposals.{$kind}");
            unset($list['urgency']);
            if ($kind === 'watering') {
                $single['next_check_on'] ??= null;
            }
            $this->assertSame($single, $list, $kind);
            $this->assertDatabaseCount("orchid_{$kind}_proposals", 1);
        }
        $before->assertJsonPath('items.0.proposals.watering.due_on', '2026-06-01');
    }

    public function test_urgency_and_order_follow_observations_forecasts_and_product_conditions(): void
    {
        $this->travelTo(Carbon::parse('2026-06-01 00:30:00', 'Asia/Tokyo'));
        $owner = UserFactory::new()->create();
        $lowZone = $this->zone($owner, 'indoor');
        $cold = $this->zone($owner, 'outdoor_shade');
        $later = $this->zone($owner, 'outdoor_shade');
        $stale = $this->zone($owner, 'outdoor_shade');
        $this->forecast($cold, '2026-06-01T01:00');
        $this->forecast($later, '2026-06-02T01:00');
        $this->forecast($stale, '2026-06-01T01:00', true);
        $low = $this->plant($owner, $lowZone, 'phalaenopsis');
        WorkLog::query()->create([
            'user_id' => $owner->id, 'loggable_id' => $low->id, 'loggable_type' => 'plant',
            'work_type' => 'fertilizing', 'worked_at' => '2026-05-25', 'product_key' => 'hyponex_orchid',
        ]);
        $move = $this->plant($owner, $cold);
        $water = $this->plant($owner, $lowZone);
        $tomorrow = $this->plant($owner, $later);
        $failed = $this->plant($owner, $stale);
        $resting = $this->plant($owner, $lowZone, 'catasetum');
        $this->observe($water, '2026-06-01 00:10:00');
        $this->observe($resting, '2026-06-01 00:10:00', '落葉して休眠中');

        $items = $this->actingAs($owner)->getJson(self::ENDPOINT)->assertOk()->json('items');
        $this->assertSame([$move->id, $water->id, $low->id, $tomorrow->id, $failed->id, $resting->id], array_column(array_column($items, 'plant'), 'id'));
        $this->assertSame(['medium', 'medium', 'low', null, null, null], array_column($items, 'urgency'));
        $this->assertSame('medium', $items[0]['proposals']['movement']['urgency']);
        $this->assertSame('medium', $items[1]['proposals']['watering']['urgency']);
        $this->assertSame('low', $items[2]['proposals']['fertilizing']['urgency']);
        $this->assertSame('2026-06-02', $items[3]['proposals']['movement']['due_on']);
        $this->assertStringContainsString('最新の取得に失敗', $items[4]['proposals']['movement']['reasons'][0]['text']);
        $this->assertSame('見送り', $items[5]['proposals']['watering']['action']);
        foreach ($items as $item) {
            $this->assertNotContains('high', array_column($item['proposals'], 'urgency'));
        }
    }

    public function test_query_count_is_constant_when_plants_and_sites_increase(): void
    {
        $owner = UserFactory::new()->create();
        $this->actingAs($owner);
        $zone = $this->zone($owner, 'outdoor_shade');
        $this->forecast($zone, '2026-06-01T01:00');
        $this->plant($owner, $zone);
        $this->travelTo(Carbon::parse('2026-06-01 00:30:00', 'Asia/Tokyo'));
        $one = $this->queryCount(1);
        for ($index = 0; $index < 6; $index++) {
            $siteZone = $this->zone($owner, 'outdoor_shade');
            $this->forecast($siteZone, '2026-06-01T01:00');
            $this->plant($owner, $siteZone);
            $this->plant($owner, $siteZone);
        }
        $many = $this->queryCount(13);
        $this->assertSame($one, $many, "1 plant / 1 site: $one; 13 plants / 7 sites: $many");
        $this->assertSame(9, $many);
    }

    private function queryCount(int $plants): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJson(self::ENDPOINT)->assertOk()->assertJsonCount($plants, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    private function plant(User $owner, ?Zone $zone = null, string $category = 'cattleya'): Plant
    {
        return Plant::query()->create([
            'user_id' => $owner->id, 'zone_id' => $zone?->id, 'name' => '株', 'category' => $category,
        ]);
    }

    private function zone(User $owner, string $exposure, ?int $siteId = null): Zone
    {
        $siteId ??= Site::query()->create(['user_id' => $owner->id, 'name' => '拠点'])->id;

        return Zone::query()->create([
            'user_id' => $owner->id, 'site_id' => $siteId, 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => $exposure,
        ]);
    }

    private function observe(Plant $plant, string $time, ?string $growth = null): void
    {
        Observation::query()->create([
            'plant_id' => $plant->id, 'observed_at' => $time, 'pot_dryness' => '乾いている', 'new_growth' => $growth,
        ]);
    }

    private function forecast(Zone $zone, string $time, bool $failed = false): void
    {
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $zone->site_id, 'last_success_at' => '2026-05-31 22:00:00',
            'last_failure_at' => $failed ? '2026-05-31 23:00:00' : null,
            'hourly' => json_encode([
                ['time' => $time, 'temperature_2m' => 8, 'precipitation' => 0, 'relative_humidity_2m' => 80],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
