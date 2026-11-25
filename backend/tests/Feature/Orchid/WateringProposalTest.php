<?php

namespace Tests\Feature\Orchid;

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
        $this->site = Site::query()->create(['user_id' => $this->owner->id, 'name' => '拠点']);
        $this->zone = Zone::query()->create([
            'user_id' => $this->owner->id, 'site_id' => $this->site->id, 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->id, 'zone_id' => $this->zone->id,
            'name' => '蘭', 'category' => 'phalaenopsis',
        ]);
        $this->endpoint = "/api/orchid/plants/{$this->plant->id}/watering-proposal";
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

    public function test_unidentified_plant_does_not_inherit_a_rest_rule(): void
    {
        $this->plant->update(['category' => 'unidentified']);
        $this->observe('乾いている', '休眠中');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.guideline.status', '未確認')
            ->assertJsonPath('evidence.guideline.source', null)
            ->assertJsonStructure(['uncertainty'])
            ->assertJsonFragment(['category_guideline']);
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
            'site_id' => $this->site->id, 'last_success_at' => '2026-11-24 22:00:00',
            'hourly' => json_encode([$hour], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり')
            ->assertJsonPath('evidence.forecast.status', 'expired')->assertJsonPath('evidence.forecast.hourly', []);

        $hour['time'] = '2026-11-25T02:00';
        DB::table('site_weather_forecasts')->where('site_id', $this->site->id)->update([
            'hourly' => json_encode([$hour], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('reasons.0.type', 'forecast')->assertJsonPath('evidence.forecast.hourly.0.relative_humidity_2m', 80);
        $this->zone->update(['exposure' => 'indoor']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今日水やり');
        Http::assertNothingSent();
    }

    public function test_evidence_is_separate_and_snapshots_preserve_earlier_inputs(): void
    {
        $this->observe('乾いている');
        $photo = Photo::query()->create([
            'user_id' => $this->owner->id, 'imageable_id' => $this->plant->id,
            'imageable_type' => 'plant', 'subject' => 'label', 'taken_at' => '2026-11-24 00:00:00', 'path' => 'fixture.png', 'thumbnail_path' => 'fixture.png',
        ]);
        $analysis = OrchidPhotoAnalysis::query()->create([
            'photo_id' => $photo->id, 'findings' => ['leaves' => 'AI'], 'correction' => ['leaves' => '訂正'],
            'original_response' => 'raw',
        ]);

        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonStructure([
            'evidence' => ['guideline', 'forecast', 'observation', 'photo_findings'],
        ])->assertJsonPath('evidence.photo_findings.effective_findings.leaves', '訂正')
            ->assertJsonMissingPath('evidence.photo_findings.original_response');
        $this->getJson($this->endpoint)->assertOk();
        $this->assertDatabaseCount('orchid_watering_proposals', 1);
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
            'user_id' => $this->owner->id, 'loggable_type' => 'plant', 'loggable_id' => $this->plant->id,
            'worked_at' => '2026-11-25 01:20:00', 'work_type' => 'watering',
        ]);

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', '鉢の中心の水苔を確認')
            ->assertJsonPath('evidence.observation.previous_watering_at', '2026-11-25 01:20:00');
    }

    private function observe(string $dryness, ?string $growth = null): void
    {
        Observation::query()->create([
            'plant_id' => $this->plant->id, 'observed_at' => '2026-11-25 01:15:00',
            'pot_dryness' => $dryness, 'new_growth' => $growth,
        ]);
    }
}
