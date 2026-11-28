<?php

namespace Tests\Feature\Orchid;

use App\Application\UseCases\Orchid\WateringIntervalAdjustment;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class WateringIntervalAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private int $userId;

    private int $plantId;

    private int $zoneId;

    protected function setUp(): void
    {
        parent::setUp();
        $user = UserFactory::new()->create();
        $this->actingAs($user);
        $this->userId = (int) $user->getKey();
        $site = Site::query()->create(['user_id' => $this->userId, 'name' => '拠点']);
        $zone = Zone::query()->create([
            'user_id' => $this->userId, 'site_id' => $site->getKey(), 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => 'indoor',
        ]);
        $this->zoneId = (int) $zone->getKey();
        $this->plantId = (int) Plant::query()->create([
            'user_id' => $this->userId, 'zone_id' => $this->zoneId, 'name' => '蘭', 'category' => 'phalaenopsis',
        ])->getKey();
        $this->epoch('2026-10-01 00:00:00');
        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00:00', 'Asia/Tokyo'));
    }

    public function test_baseline_categories_and_sources_are_fixed(): void
    {
        $data = json_decode(file_get_contents(resource_path('data/orchid-watering-intervals.json')), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'phalaenopsis' => [8.5, ['https://www.ebinayouran.com/howto.html'], '海老名洋蘭園「胡蝶蘭の育て方」水やり'],
            'cattleya' => [7, ['https://www.ran-yamanoi.com/communication/post-959/'], 'カトレア'],
            'mini_phalaenopsis' => [7, ['https://www.kochoran.ne.jp/midi/'], '幸福の胡蝶蘭屋さん「ミディ・ミニ胡蝶蘭の育て方」水やり'],
            'cymbidium' => [2.5, ['https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003078.html', 'https://uki-youranen.com/howto/'], '東海市「シンビジウムの年間管理表」水やり、うき洋蘭園「家での管理方法(水やり)」春'],
        ], array_map(static fn (array $row): array => [$row['interval_days'], $row['sources'], $row['section']], $data));
        foreach ($data as $row) {
            self::assertTrue($row['provisional']);
        }
    }

    public function test_threshold_latest_watering_and_payload_compatibility(): void
    {
        $this->cycle('2026-10-05', '2026-10-10');
        $this->cycle('2026-10-15', '2026-10-21');
        $this->water('2026-11-24 23:59:59');
        $this->observe('2026-11-25 00:00:01', 'まだ湿っていた');
        $endpoint = "/api/orchid/plants/{$this->plantId}/watering-proposal";
        $before = $this->getJson($endpoint)->assertOk()->assertJsonMissingPath('next_check_on')->getContent();
        $this->observe('2026-11-20 17:00:00');
        $this->water('2026-11-13 10:00:00');
        $after = $this->getJson($endpoint)->assertOk()
            ->assertJsonPath('next_check_on', '2026-11-30')
            ->assertJsonPath('evidence.interval_adjustment.sample_count', 3)
            ->assertJsonPath('evidence.interval_adjustment.median_days', 6)
            ->assertJsonPath('evidence.interval_adjustment.rule_version', 'interval-v1')->json();
        unset($after['next_check_on'], $after['evidence']['interval_adjustment']);
        self::assertSame($before, response()->json($after)->getContent());
    }

    public function test_median_uses_latest_five_with_same_day_and_jst_midnight(): void
    {
        $this->cycle('2026-10-02', '2026-10-14');
        $this->water('2026-11-01 23:59:59');
        $this->observe('2026-11-02 00:00:01');
        $this->cycle('2026-11-04', '2026-11-04');
        $this->cycle('2026-11-06', '2026-11-10');
        $this->cycle('2026-11-11', '2026-11-19');
        $this->cycle('2026-11-20', '2026-11-25');
        $this->water('2026-11-20 06:00:00');
        $result = $this->adjustment('2026-11-20 06:00:00');
        self::assertSame(5, $result['evidence']['sample_count']);
        self::assertEquals(4, $result['evidence']['median_days']);
        self::assertSame(5, $result['evidence']['interval_days']);
        self::assertSame('2026-11-25', $result['next_check_on']);
    }

    public function test_wet_entries_and_later_dry_entries_do_not_replace_first_dry_observation(): void
    {
        $this->water('2026-10-05 06:00:00');
        $this->observe('2026-10-05 07:00:00', 'まだ湿っていた');
        $this->observe('2026-10-09 08:00:00');
        $this->observe('2026-10-13 08:00:00');
        $this->cycle('2026-10-14', '2026-10-16');
        $this->cycle('2026-10-17', '2026-10-24');
        $this->cycle('2026-10-25', '2026-10-25');
        $result = $this->adjustment('2026-10-25 06:00:00');
        self::assertEquals(3, $result['evidence']['median_days']);
        self::assertSame('2026-11-25', $result['next_check_on']);
        $this->water('2026-10-08 06:00:00');
        self::assertEquals(1.5, $this->adjustment('2026-10-25 06:00:00')['evidence']['median_days']);
    }

    public function test_midnight_difference_is_calculated_in_jst(): void
    {
        foreach (['2026-11-04' => '2026-11-05', '2026-11-08' => '2026-11-09', '2026-11-16' => '2026-11-17'] as $wet => $dry) {
            $this->water($wet.' 23:59:59');
            $this->observe($dry.' 00:00:01');
        }

        self::assertEquals(1, $this->adjustment('2026-11-16 23:59:59')['evidence']['median_days']);
    }

    public function test_future_and_same_timestamp_observations_do_not_count(): void
    {
        $this->cycle('2026-10-02', '2026-10-04');
        $this->cycle('2026-10-06', '2026-10-08');
        $this->water('2026-11-25 06:00:00');
        $this->observe('2026-11-25 06:00:00');
        $this->observe('2026-11-25 08:00:00');
        $this->observe('2026-11-25 10:00:00');

        self::assertNull($this->adjustment('2026-11-25 06:00:00'));
        DB::table('observations')->where('observed_at', '<', '2026-11-25 09:00:00')
            ->where('observed_at', '>=', '2026-11-25 06:00:00')->delete();
        self::assertNull($this->adjustment('2026-11-25 06:00:00'));
    }

    public function test_dry_observation_equal_to_epoch_boundary_reduces_sample_count(): void
    {
        $this->cycle('2026-10-02', '2026-10-04');
        $this->cycle('2026-10-06', '2026-10-08');
        $this->water('2026-10-10 05:59:59');
        $this->observe('2026-10-10 06:00:00');
        $this->epoch('2026-10-10 06:00:00');
        self::assertNull($this->adjustment('2026-10-10 05:59:59'));

        $this->observe('2026-10-10 05:59:58');
        self::assertNull($this->adjustment('2026-10-10 05:59:59'));
    }

    public function test_watering_equal_to_epoch_boundary_reduces_sample_count(): void
    {
        $this->epoch('2026-10-05 06:00:00');
        $this->cycle('2026-10-05', '2026-10-07');
        $this->cycle('2026-10-09', '2026-10-12');
        $this->cycle('2026-10-15', '2026-10-18');

        self::assertNull($this->adjustment('2026-10-15 06:00:00'));
    }

    public function test_epoch_boundary_excludes_exact_watering_and_exact_dryness(): void
    {
        $this->cycle('2026-10-02', '2026-10-04');
        $this->water('2026-10-05 05:59:59');
        $this->observe('2026-10-05 06:00:00');
        $this->epoch('2026-10-05 06:00:00');
        self::assertNull($this->adjustment('2026-10-05 06:00:00'));
        $this->cycle('2026-10-05', '2026-10-07');
        $this->cycle('2026-10-09', '2026-10-12');
        $this->cycle('2026-10-15', '2026-10-18');
        self::assertNull($this->adjustment('2026-10-15 06:00:00'));
        $this->water('2026-10-05 06:00:01');
        self::assertSame(3, $this->adjustment('2026-10-15 06:00:00')['evidence']['sample_count']);
        $this->epoch('2026-11-01 06:00:00');
        $this->water('2026-11-01 06:00:00');
        self::assertNull($this->adjustment('2026-11-01 06:00:00'));
        $this->water('2026-11-01 06:00:01');
        self::assertNull($this->adjustment('2026-11-01 06:00:01'));
    }

    #[DataProvider('excludedConditions')]
    public function test_unsupported_category_and_unproven_indoor_epoch_are_excluded(string $category, ?string $exposure, bool $certain, bool $hasZone): void
    {
        DB::table('zones')->where('id', $this->zoneId)->update(['exposure' => $exposure, 'rain_exposure' => 'sheltered']);
        DB::table('orchid_condition_epochs')->where('plant_id', $this->plantId)
            ->update(['certain' => $certain, 'zone_id' => $hasZone ? $this->zoneId : null]);
        $this->cycle('2026-10-02', '2026-10-04');
        $this->cycle('2026-10-05', '2026-10-07');
        $this->cycle('2026-10-09', '2026-10-12');
        self::assertNull($this->adjustment('2026-10-09 06:00:00', $category));
    }

    public static function excludedConditions(): array
    {
        return [
            'other' => ['other_orchid', 'indoor', true, true],
            'unidentified' => ['unidentified', 'indoor', true, true],
            'unsupported' => ['vanda', 'indoor', true, true],
            'shaded' => ['phalaenopsis', 'outdoor_shade', true, true],
            'sun' => ['phalaenopsis', 'outdoor_part_sun', true, true],
            'unknown exposure' => ['phalaenopsis', null, true, true],
            'uncertain epoch' => ['phalaenopsis', 'indoor', false, true],
            'missing zone' => ['phalaenopsis', 'indoor', true, false],
        ];
    }

    public function test_baseline_bounds_do_not_reverse_and_clamp_handles_reversed_bounds(): void
    {
        self::assertSame([5, 12], WateringIntervalAdjustment::bounds(8.5));
        self::assertSame([4, 10], WateringIntervalAdjustment::bounds(7));
        self::assertSame([2, 3], WateringIntervalAdjustment::bounds(2.5));
        self::assertSame(5, WateringIntervalAdjustment::clamp(4.49, 5, 12));
        self::assertSame(5, WateringIntervalAdjustment::clamp(5.49, 5, 12));
        self::assertSame(6, WateringIntervalAdjustment::clamp(5.5, 5, 12));
        self::assertSame(12, WateringIntervalAdjustment::clamp(13, 5, 12));
        self::assertNull(WateringIntervalAdjustment::clamp(4, 5, 3));
    }

    public function test_moving_outdoors_after_last_watering_preserves_the_unadjusted_response(): void
    {
        $plant = Plant::query()->findOrFail($this->plantId);
        $outdoor = Zone::query()->create([
            'user_id' => $this->userId, 'site_id' => Zone::query()->findOrFail($this->zoneId)->site_id,
            'name' => '屋外', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
            'exposure' => 'outdoor_shade', 'rain_exposure' => 'sheltered',
        ]);
        $this->assertEpochChangeDisablesAdjustment(function () use ($plant, $outdoor): void {
            $plant->update(['zone_id' => $outdoor->getKey()]);
            $this->epoch('2026-11-24 07:00:00');
            DB::table('orchid_condition_epochs')->where('plant_id', $this->plantId)->where('version', 2)
                ->update(['zone_id' => $outdoor->getKey()]);
        });
    }

    public function test_repotting_after_last_watering_preserves_the_unadjusted_response(): void
    {
        $this->assertEpochChangeDisablesAdjustment(fn () => $this->epoch('2026-11-24 07:00:00'));
    }

    private function assertEpochChangeDisablesAdjustment(callable $changeEpoch): void
    {
        $this->cycle('2026-11-04', '2026-11-08');
        $this->cycle('2026-11-10', '2026-11-16');
        $this->cycle('2026-11-17', '2026-11-22');
        $this->water('2026-11-24 06:00:00');
        $endpoint = "/api/orchid/plants/{$this->plantId}/watering-proposal";
        $this->getJson($endpoint)->assertOk()->assertJsonPath('evidence.interval_adjustment.sample_count', 3);

        $changeEpoch();
        $after = $this->getJson($endpoint)->assertOk()->assertJsonMissingPath('next_check_on')
            ->assertJsonMissingPath('evidence.interval_adjustment')->getContent();
        $observations = DB::table('observations')->where('plant_id', $this->plantId)
            ->where('observed_at', '2026-11-08 08:00:00');
        $observations->update(['pot_dryness' => 'まだ湿っていた']);
        self::assertSame($this->getJson($endpoint)->assertOk()->getContent(), $after);
    }

    public function test_duplicate_and_nearby_waterings_cannot_inflate_the_sample_count(): void
    {
        $this->cycle('2026-11-04', '2026-11-08');
        $this->cycle('2026-11-10', '2026-11-16');
        $this->cycle('2026-11-17', '2026-11-22');
        $lastWatering = '2026-11-17 06:00:00';
        $before = $this->adjustment($lastWatering);

        $this->water('2026-11-04 06:00:00');
        self::assertNotNull($before);
        self::assertSame($before, $this->adjustment($lastWatering));

        $this->water('2026-11-04 06:00:01');
        $after = $this->adjustment($lastWatering);
        self::assertSame($before['next_check_on'], $after['next_check_on']);
        self::assertSame(3, $after['evidence']['sample_count']);
        self::assertSame($before['evidence']['median_days'], $after['evidence']['median_days']);
        self::assertSame(['no_dry_observation' => 1], $after['evidence']['excluded_reasons']);
    }

    public function test_future_watering_is_ignored_by_the_proposal_and_cycle_exclusions(): void
    {
        $this->cycle('2026-11-04', '2026-11-08');
        $this->cycle('2026-11-10', '2026-11-16');
        $this->cycle('2026-11-17', '2026-11-22');
        $endpoint = "/api/orchid/plants/{$this->plantId}/watering-proposal";
        $before = $this->getJson($endpoint)->assertOk()->assertJsonPath('evidence.interval_adjustment.sample_count', 3)
            ->getContent();

        $this->water('2026-11-25 09:00:01');
        self::assertSame($before, $this->getJson($endpoint)->assertOk()->getContent());
    }

    private function epoch(string $at): void
    {
        DB::table('orchid_condition_epochs')->insert([
            'plant_id' => $this->plantId, 'started_at' => $at,
            'version' => DB::table('orchid_condition_epochs')->where('plant_id', $this->plantId)->count() + 1,
            'zone_id' => $this->zoneId, 'certain' => true,
        ]);
    }

    private function cycle(string $wetDay, string $dryDay): void
    {
        $this->water($wetDay.' 06:00:00');
        $this->observe($dryDay.' 08:00:00');
    }

    private function water(string $at): void
    {
        DB::table('work_logs')->insert([
            'user_id' => $this->userId, 'loggable_type' => 'plant', 'loggable_id' => $this->plantId,
            'worked_at' => $at, 'work_type' => 'watering',
        ]);
    }

    private function observe(string $at, string $dryness = '乾いた'): void
    {
        DB::table('observations')->insert(['plant_id' => $this->plantId, 'observed_at' => $at, 'pot_dryness' => $dryness]);
    }

    private function adjustment(string $watering, string $category = 'phalaenopsis'): ?array
    {
        return app(WateringIntervalAdjustment::class)->calculate($this->userId, $this->plantId, $category, $watering, now('Asia/Tokyo'));
    }
}
