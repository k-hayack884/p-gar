<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Photo;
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

final class CareProposalsParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-01 00:30:00', 'Asia/Tokyo'));
    }

    public function test_list_matches_single_proposals_with_independent_observations_and_scoped_inputs(): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $outdoors = $this->zone($owner, $site, 'outdoor_shade');
        $this->zone($owner, $site, 'indoor');
        $this->zone($owner, $site, 'indoor')->update(['cultivation_type' => 'vegetable']);
        $this->zone($other, $site, 'indoor');
        $plant = $this->plant($owner, $outdoors, 'cattleya');
        foreach (['2026-05-28', '2026-05-30'] as $day) {
            $this->log($plant, 'watering', $day);
        }
        $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        $this->log($plant, 'fertilizing', '2026-05-31', $other, 'tosho');
        $this->observe($plant, '2026-05-31 20:00:00', ['medium_degradation' => '劣化あり']);
        $this->observe($plant, '2026-06-01 00:10:00', ['pot_dryness' => '乾いている']);
        $photo = Photo::query()->create([
            'user_id' => $other->id, 'imageable_id' => $plant->id, 'imageable_type' => 'plant',
            'subject' => 'label', 'taken_at' => '2026-05-31 20:00:00',
            'path' => 'fixture.png', 'thumbnail_path' => 'fixture.png',
        ]);
        OrchidPhotoAnalysis::query()->create(['photo_id' => $photo->id, 'findings' => ['leaves' => 'fixture']]);
        $this->forecast($site, 8);
        $this->actingAs($owner);

        $this->assertProposalParity($plant);
    }

    public function test_list_matches_single_proposals_when_zone_references_another_owners_site(): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $other->id, 'name' => '別の拠点']);
        $plant = $this->plant($owner, $this->zone($owner, $site, 'outdoor_shade'), 'cattleya');
        $this->forecast($site, 8);
        $this->actingAs($owner);

        $this->assertProposalParity($plant);
    }

    public function test_movement_calculation_time_requires_a_matching_fingerprint(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $plant = $this->plant($owner, $this->zone($owner, $site, 'outdoor_shade'), 'cattleya');
        $this->actingAs($owner);
        $this->assertProposalParity($plant);

        $this->travel(1)->minutes();
        $this->forecast($site, 8);
        $this->assertNull($this->items()[0]['proposals']['movement']['calculated_at']);
        $this->assertProposalParity($plant);
    }

    public function test_item_urgency_uses_the_highest_proposal_urgency(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $plant = $this->plant($owner, $this->zone($owner, $site, 'indoor'), 'phalaenopsis');
        $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        $this->observe($plant, '2026-06-01 00:10:00', ['pot_dryness' => '乾いている']);

        $item = $this->actingAs($owner)->items()[0];
        $this->assertSame('medium', $item['proposals']['watering']['urgency']);
        $this->assertSame('low', $item['proposals']['fertilizing']['urgency']);
        $this->assertSame('medium', $item['urgency']);
    }

    public function test_equal_urgency_items_sort_by_deadlines_at_that_urgency(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $zone = $this->zone($owner, $site, 'indoor');
        $later = $this->plant($owner, $zone, 'cymbidium');
        $earlier = $this->plant($owner, $zone, 'cattleya');
        foreach ([$later, $earlier] as $plant) {
            $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        }

        $items = $this->actingAs($owner)->items();
        $this->assertSame(['low', 'low'], array_column($items, 'urgency'));
        $this->assertSame([$earlier->id, $later->id], array_column(array_column($items, 'plant'), 'id'));
        $this->assertSame('2026-06-30', $items[0]['proposals']['fertilizing']['due_on']);
        $this->assertSame('2026-09-30', $items[1]['proposals']['fertilizing']['due_on']);
    }

    public function test_watering_and_fertilizing_urgency_require_known_placement(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $plant = $this->plant($owner, $this->zone($owner, $site, null), 'phalaenopsis');
        $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        $this->observe($plant, '2026-06-01 00:10:00', ['pot_dryness' => '乾いている']);

        $item = $this->actingAs($owner)->items()[0];
        $this->assertSame('今日水やり', $item['proposals']['watering']['action']);
        $this->assertSame('次の水やり時に施肥', $item['proposals']['fertilizing']['status']);
        $this->assertNull($item['proposals']['watering']['urgency']);
        $this->assertNull($item['proposals']['fertilizing']['urgency']);
        $this->assertNull($item['urgency']);
    }

    public function test_movement_urgency_takes_precedence_over_fertilizing(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $plant = $this->plant($owner, $this->zone($owner, $site, 'outdoor_shade'), 'cattleya');
        $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        $this->forecast($site, 8);

        $item = $this->actingAs($owner)->items()[0];
        $this->assertNull($item['proposals']['watering']['urgency']);
        $this->assertSame('medium', $item['proposals']['movement']['urgency']);
        $this->assertSame('low', $item['proposals']['fertilizing']['urgency']);
        $this->assertSame('medium', $item['urgency']);
    }

    public function test_list_scopes_photos_to_each_plant_and_ignores_future_inputs(): void
    {
        $owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $zone = $this->zone($owner, $site, 'indoor');
        $first = $this->plant($owner, $zone, 'phalaenopsis');
        $second = $this->plant($owner, $zone, 'phalaenopsis');
        $this->log($first, 'watering', '2026-05-28');
        $this->log($first, 'watering', '2026-06-02');
        $this->observe($first, '2026-06-01 01:00:00', ['pot_dryness' => '湿っている']);
        $this->addAnalyzedPhoto($first, '2026-06-01 01:00:00');
        $this->addAnalyzedPhoto($second, '2026-05-31 20:00:00');
        $this->actingAs($owner);

        $this->assertProposalParity($first, $second);
    }

    public function test_watering_urgency_is_null_when_zone_is_unavailable(): void
    {
        $owner = UserFactory::new()->create();
        $other = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $other->id, 'name' => '別の拠点']);
        $plant = $this->plant($owner, $this->zone($other, $site, 'indoor'), 'phalaenopsis');
        $this->log($plant, 'fertilizing', '2026-05-25', product: 'hyponex_orchid');
        $this->observe($plant, '2026-06-01 00:10:00', ['pot_dryness' => '乾いている']);

        $item = $this->actingAs($owner)->items()[0];
        $this->assertNull($item['zone']);
        $this->assertSame('今日水やり', $item['proposals']['watering']['action']);
        $this->assertNull($item['proposals']['watering']['urgency']);
        $this->assertNull($item['urgency']);
    }

    private function addAnalyzedPhoto(Plant $plant, string $time): void
    {
        $photo = Photo::query()->create([
            'user_id' => $plant->user_id, 'imageable_id' => $plant->id, 'imageable_type' => 'plant',
            'subject' => 'label', 'taken_at' => $time,
            'path' => 'fixture.png', 'thumbnail_path' => 'fixture.png',
        ]);
        OrchidPhotoAnalysis::query()->create(['photo_id' => $photo->id, 'findings' => ['leaves' => 'fixture']]);
    }

    private function assertProposalParity(Plant ...$plants): void
    {
        $singlesByPlant = [];
        foreach ($plants as $plant) {
            foreach (['watering', 'fertilizing', 'repotting', 'movement'] as $kind) {
                $singlesByPlant[$plant->id][$kind] = $this->getJson("/api/orchid/plants/{$plant->id}/{$kind}-proposal")->assertOk()->json();
            }
        }

        $items = $this->items();
        $this->assertCount(count($plants), $items);
        $listedIds = array_column(array_column($items, 'plant'), 'id');
        $this->assertEqualsCanonicalizing(array_keys($singlesByPlant), $listedIds);

        foreach ($items as $item) {
            $plantId = $item['plant']['id'];
            $singles = $singlesByPlant[$plantId];
            $singles['watering']['next_check_on'] ??= null;
            foreach ($singles as $kind => $single) {
                $listed = $item['proposals'][$kind];
                unset($listed['urgency']);
                $this->assertSame($single, $listed, "Plant {$plantId}: {$kind}");
            }
        }
    }

    private function items(): array
    {
        return $this->getJson('/api/orchid/care-proposals')->assertOk()->json('items');
    }

    private function zone(User $owner, Site $site, ?string $exposure): Zone
    {
        return Zone::query()->create([
            'user_id' => $owner->id, 'site_id' => $site->id, 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => $exposure,
        ]);
    }

    private function plant(User $owner, Zone $zone, string $category): Plant
    {
        return Plant::query()->create([
            'user_id' => $owner->id, 'zone_id' => $zone->id, 'name' => '株', 'category' => $category,
        ]);
    }

    private function log(Plant $plant, string $type, string $day, ?User $owner = null, ?string $product = null): void
    {
        WorkLog::query()->create([
            'user_id' => $owner?->id ?? $plant->user_id, 'loggable_id' => $plant->id, 'loggable_type' => 'plant',
            'work_type' => $type, 'worked_at' => $day, 'product_key' => $product,
        ]);
    }

    private function observe(Plant $plant, string $time, array $fields): void
    {
        Observation::query()->create(['plant_id' => $plant->id, 'observed_at' => $time] + $fields);
    }

    private function forecast(Site $site, int $temperature): void
    {
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $site->id, 'last_success_at' => '2026-05-31 22:00:00',
            'hourly' => json_encode([
                ['time' => '2026-06-01T01:00', 'temperature_2m' => $temperature, 'precipitation' => 0, 'relative_humidity_2m' => 80],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
