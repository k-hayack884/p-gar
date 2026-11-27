<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Photo;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class WateringProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Plant $plant;

    private Site $site;

    private Zone $zone;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-24 16:30:00', 'UTC'));
        Http::fake();
        $this->owner = UserFactory::new()->create();
        $this->site = Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '拠点']);
        $this->zone = Zone::query()->create([
            'user_id' => $this->owner->getKey(), 'site_id' => $this->site->getKey(), 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->getKey(), 'zone_id' => $this->zone->getKey(),
            'name' => '蘭', 'category' => 'phalaenopsis',
        ]);
        $this->endpoint = "/api/orchid/plants/{$this->plant->getKey()}/watering-proposal";
        $this->actingAs($this->owner);
    }

    public function test_foreign_and_non_orchid_plants_are_rejected(): void
    {
        $this->actingAs(UserFactory::new()->create())->getJson($this->endpoint)->assertNotFound();
        $this->plant->update(['category' => 'tomato']);
        $this->actingAs($this->owner)->getJson($this->endpoint)->assertNotFound();
        $this->assertDatabaseEmpty('orchid_watering_proposals');
    }

    public function test_jst_deadline_and_confirmation_when_dryness_and_photo_are_missing(): void
    {
        $response = $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('due_on', '2026-11-25')
            ->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('evidence.photo_findings', null)
            ->assertJsonPath('evidence.forecast.status', 'missing')
            ->assertJsonPath('evidence.guideline.source.provisional', true)
            ->assertJsonPath('evidence.guideline.source.section', 'コチョウラン');
        $this->assertContains('pot_center_dryness', $response->json('unconfirmed'));
        $this->assertContains('photo_findings', $response->json('unconfirmed'));
        Http::assertNothingSent();
    }

    public function test_unidentified_plant_in_dormancy_requires_confirmation_without_a_nobile_guideline(): void
    {
        $this->plant->update(['category' => 'unidentified']);
        $this->observe('乾いている', '休眠中');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('reasons.0.text', '休眠の観察があるため、株の状態と水管理の基準を確認してください。')
            ->assertJsonPath('evidence.guideline.status', '未確認')
            ->assertJsonPath('evidence.guideline.source', null)
            ->assertJsonPath('uncertainty', 'カテゴリ別の基準は未確認です。洋ラン一般の目安として鉢内の乾きに沿って判断しています。')
            ->assertJsonFragment(['category_guideline']);
    }

    #[DataProvider('generalOrchidWateringCases')]
    public function test_unidentified_and_other_orchid_have_the_same_watering_action_and_due_date(
        ?string $dryness,
        ?string $growth,
        string $exposure,
        ?string $rainExposure,
        bool $rainForecast,
    ): void {
        $this->zone->update(['exposure' => $exposure, 'rain_exposure' => $rainExposure]);
        if ($dryness !== null) {
            $this->observe($dryness, $growth);
        }
        if ($rainForecast) {
            DB::table('site_weather_forecasts')->insert([
                'site_id' => $this->site->getKey(),
                'last_success_at' => '2026-11-24 22:00:00',
                'hourly' => json_encode([
                    ['time' => '2026-11-25T02:00', 'precipitation' => 1, 'relative_humidity_2m' => 80],
                ], JSON_THROW_ON_ERROR),
            ]);
        }

        $this->plant->update(['category' => 'other_orchid']);
        $general = $this->getJson($this->endpoint)->assertOk()
            ->assertJsonStructure(['action', 'due_on']);

        $this->plant->update(['category' => 'unidentified']);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', $general->json('action'))
            ->assertJsonPath('due_on', $general->json('due_on'));
        Http::assertNothingSent();
    }

    public static function generalOrchidWateringCases(): array
    {
        return [
            'dry indoors' => ['乾いている', null, 'indoor', null, false],
            'wet indoors' => ['まだ湿っている', null, 'indoor', null, false],
            'dormant and dry indoors' => ['乾いている', '休眠中', 'indoor', null, false],
            'no observation indoors' => [null, null, 'indoor', null, false],
            'dry outdoors with rain forecast' => ['乾いている', null, 'outdoor_shade', 'exposed', true],
            'dry outdoors with rain forecast and unknown exposure' => ['乾いている', null, 'outdoor_shade', null, true],
        ];
    }

    public function test_observed_dormancy_and_wetness_defer_watering(): void
    {
        $this->plant->update(['category' => 'catasetum']);
        $this->observe('乾いている', '落葉して休眠中');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '見送り')
            ->assertJsonPath('reasons.0.type', 'guideline');
        $this->observe('まだ湿っていた');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '見送り')
            ->assertJsonPath('reasons.0.type', 'observation');
    }

    public function test_forecast_expiration_uses_coverage_and_rain_requires_outdoor_exposure(): void
    {
        $this->zone->update(['exposure' => 'outdoor_shade', 'rain_exposure' => 'exposed']);
        $this->observe('乾いている');
        $hour = ['time' => '2026-11-24T23:00', 'precipitation' => 1, 'relative_humidity_2m' => 80];
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $this->site->getKey(), 'last_success_at' => '2026-11-24 22:00:00',
            'hourly' => json_encode([$hour], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.forecast.status', 'expired')->assertJsonPath('evidence.forecast.hourly', []);

        $hour['time'] = '2026-11-25T02:00';
        DB::table('site_weather_forecasts')->where('site_id', $this->site->getKey())->update([
            'hourly' => json_encode([$hour], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('reasons.0.type', 'forecast')->assertJsonPath('evidence.forecast.hourly.0.relative_humidity_2m', 80);
        $this->zone->update(['rain_exposure' => null]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('reasons.0.type', 'forecast');
        $this->zone->update(['rain_exposure' => 'sheltered']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり');
        $this->zone->update(['exposure' => 'indoor', 'rain_exposure' => 'exposed']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり');
        Http::assertNothingSent();
    }

    public function test_rain_forecast_requires_confirmation_when_placement_exposure_is_unknown(): void
    {
        $this->observe('乾いている');
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $this->site->getKey(), 'last_success_at' => '2026-11-24 22:00:00',
            'hourly' => json_encode([
                ['time' => '2026-11-25T02:00', 'precipitation' => 1, 'relative_humidity_2m' => 80],
            ], JSON_THROW_ON_ERROR),
        ]);

        $response = $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('reasons.0.type', 'forecast');
        $this->assertContains('placement', $response->json('unconfirmed'));
        Http::assertNothingSent();
    }

    public function test_observation_terms_accept_surrounding_full_width_spaces(): void
    {
        $this->plant->update(['category' => 'catasetum']);
        $this->observe(' 　乾いている　 ', '　生育中　');

        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり');
        $this->assertNotContains('pot_center_dryness', $response->json('unconfirmed'));
        $this->assertNotContains('growth_stage', $response->json('unconfirmed'));
    }

    public function test_future_observation_does_not_override_current_dryness(): void
    {
        $this->observe('乾いている');
        $this->observe('湿っている', observedAt: '2026-11-25 01:45:00');

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.observation.record.pot_dryness', '乾いている');
    }

    public function test_future_watering_does_not_override_previous_watering(): void
    {
        $this->observe('乾いている');
        foreach (['2026-11-25 01:00:00', '2026-11-25 01:45:00'] as $workedAt) {
            DB::table('work_logs')->insert([
                'user_id' => $this->owner->getKey(), 'loggable_type' => 'plant', 'loggable_id' => $this->plant->getKey(),
                'worked_at' => $workedAt, 'work_type' => 'watering',
            ]);
        }

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.observation.previous_watering_at', '2026-11-25 01:00:00');
    }

    #[DataProvider('irrelevantRainHours')]
    public function test_irrelevant_hourly_rain_does_not_affect_watering(string $time): void
    {
        $this->zone->update(['exposure' => 'outdoor_shade', 'rain_exposure' => 'exposed']);
        $this->observe('乾いている');
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $this->site->getKey(), 'last_success_at' => '2026-11-24 22:00:00',
            'hourly' => json_encode([
                ['time' => $time, 'precipitation' => 1, 'relative_humidity_2m' => 80],
                ['time' => '2026-11-25T02:00', 'precipitation' => 0, 'relative_humidity_2m' => 60],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.forecast.status', 'available')
            ->assertJsonCount(1, 'evidence.forecast.hourly');
    }

    public static function irrelevantRainHours(): array
    {
        return [
            'earlier hour today' => ['2026-11-25T00:00'],
            'tomorrow' => ['2026-11-26T02:00'],
        ];
    }

    public function test_actual_rain_exposure_is_unconfirmed_outdoors(): void
    {
        $this->zone->update(['exposure' => 'outdoor_shade', 'rain_exposure' => 'sheltered']);
        $outdoors = $this->getJson($this->endpoint)->assertOk();
        $this->assertContains('actual_rain_exposure', $outdoors->json('unconfirmed'));

        $this->zone->update(['exposure' => 'indoor']);
        $indoors = $this->getJson($this->endpoint)->assertOk();
        $this->assertNotContains('actual_rain_exposure', $indoors->json('unconfirmed'));
    }

    public function test_evidence_is_separate_and_snapshots_preserve_earlier_inputs(): void
    {
        $this->observe('乾いている');
        $photo = Photo::query()->create([
            'user_id' => $this->owner->getKey(), 'imageable_id' => $this->plant->getKey(),
            'imageable_type' => 'plant', 'subject' => 'label', 'taken_at' => '2026-11-24 00:00:00', 'path' => 'fixture.png', 'thumbnail_path' => 'fixture.png',
        ]);
        $analysis = OrchidPhotoAnalysis::query()->create([
            'photo_id' => $photo->getKey(), 'findings' => ['leaves' => 'AI'], 'correction' => ['leaves' => '訂正'],
            'original_response' => 'raw',
        ]);

        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonStructure([
            'evidence' => ['guideline', 'forecast', 'observation', 'photo_findings'],
        ])->assertJsonPath('evidence.photo_findings.effective_findings.leaves', '訂正')
            ->assertJsonMissingPath('evidence.photo_findings.original_response');
        $calculatedAt = DB::table('orchid_watering_proposals')->value('calculated_at');
        $this->travel(1)->minute();
        $this->getJson($this->endpoint)->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('orchid_watering_proposals', 1);
        $this->assertDatabaseHas('orchid_watering_proposals', ['calculated_at' => $calculatedAt]);
        $analysis->update(['correction' => ['leaves' => '再訂正']]);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.photo_findings.effective_findings.leaves', '再訂正');
        $this->assertDatabaseCount('orchid_watering_proposals', 2);
        $original = DB::table('orchid_watering_proposals')->oldest('id')->value('payload');
        $this->assertEquals($response->json(), json_decode($original, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_watering_after_the_latest_observation_requires_a_new_check(): void
    {
        $this->observe('乾いている');
        DB::table('work_logs')->insert([
            'user_id' => $this->owner->getKey(), 'loggable_type' => 'plant', 'loggable_id' => $this->plant->getKey(),
            'worked_at' => '2026-11-25 01:20:00', 'work_type' => 'watering',
        ]);

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('evidence.observation.previous_watering_at', '2026-11-25 01:20:00');
    }

    public function test_only_observations_from_the_current_jst_day_inform_dryness(): void
    {
        $this->observe('乾いている', observedAt: '2026-11-24 23:55:00');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '鉢の中心の水苔を確認');

        $this->observe('乾いている', observedAt: '2026-11-25 00:05:00');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり');
    }

    public function test_guidelines_cover_the_named_orchid_categories(): void
    {
        $guidelines = json_decode(file_get_contents(resource_path('data/orchid-watering-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertCount(18, $guidelines);
        $this->assertEqualsCanonicalizing(
            array_diff(OrchidPlant::CATEGORIES, ['other_orchid']),
            array_keys($guidelines),
        );
        foreach ($guidelines as $guideline) {
            $this->assertNotSame('', trim($guideline['section']));
            $this->assertTrue($guideline['provisional']);
            $this->assertNotSame('', trim($guideline['watering']));
            $this->assertNotEmpty($guideline['sources']);
            foreach ($guideline['sources'] as $url) {
                $this->assertStringStartsWith('https://', $url);
            }
        }
    }

    public function test_phalaenopsis_watering_guideline_preserves_the_reviewed_text_and_source(): void
    {
        $guidelines = json_decode(file_get_contents(resource_path('data/orchid-watering-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            '春から秋は植え込み材料が乾いたらたっぷり与え、長雨や低温時は控える。冬は乾かし気味にし、過湿を避ける。固定の日数より鉢内の乾き具合を優先する。',
            $guidelines['phalaenopsis']['watering'],
        );
        $this->assertSame(
            ['https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003086.html'],
            $guidelines['phalaenopsis']['sources'],
        );
    }

    public function test_failed_and_foreign_photo_analyses_are_excluded(): void
    {
        $photoAttributes = [
            'imageable_id' => $this->plant->getKey(), 'imageable_type' => 'plant',
            'subject' => 'label', 'taken_at' => '2026-11-24 00:00:00',
            'path' => 'fixture.png', 'thumbnail_path' => 'fixture.png',
        ];
        $failed = Photo::query()->create($photoAttributes + ['user_id' => $this->owner->getKey()]);
        OrchidPhotoAnalysis::query()->create([
            'photo_id' => $failed->getKey(), 'failure_reason' => 'fixture failure',
        ]);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.photo_findings', null);

        $foreign = Photo::query()->create($photoAttributes + ['user_id' => UserFactory::new()->create()->getKey()]);
        OrchidPhotoAnalysis::query()->create([
            'photo_id' => $foreign->getKey(), 'findings' => ['leaves' => 'fixture'],
        ]);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.photo_findings', null);
    }

    public function test_foreign_zone_and_other_plant_watering_are_excluded(): void
    {
        $otherPlant = Plant::query()->create([
            'user_id' => $this->owner->getKey(), 'zone_id' => $this->zone->getKey(),
            'name' => '別株', 'category' => 'phalaenopsis',
        ]);
        DB::table('work_logs')->insert([
            'user_id' => $this->owner->getKey(), 'loggable_type' => 'plant', 'loggable_id' => $otherPlant->getKey(),
            'worked_at' => '2026-11-25 01:20:00', 'work_type' => 'watering',
        ]);
        $foreignUser = UserFactory::new()->create();
        $foreignSite = Site::query()->create(['user_id' => $foreignUser->getKey(), 'name' => '他の拠点']);
        $foreignZone = Zone::query()->create([
            'user_id' => $foreignUser->getKey(), 'site_id' => $foreignSite->getKey(),
            'name' => '他の置き場', 'exposure' => 'outdoor_shade', 'rain_exposure' => 'exposed',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
        $this->plant->update(['zone_id' => $foreignZone->getKey()]);
        $this->observe('乾いている');

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.observation.placement', null)
            ->assertJsonPath('evidence.observation.previous_watering_at', null);
    }

    private function observe(string $dryness, ?string $growth = null, string $observedAt = '2026-11-25 01:15:00'): void
    {
        Observation::query()->create([
            'plant_id' => $this->plant->getKey(), 'observed_at' => $observedAt,
            'pot_dryness' => $dryness, 'new_growth' => $growth,
        ]);
    }
}
