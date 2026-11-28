<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MoistureCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_uuid_replay_preserves_the_server_jst_timestamp_and_never_logs_watering(): void
    {
        $plant = $this->plant();
        $url = $this->url($plant);
        $this->postJson($url, [])->assertUnprocessable();
        $this->travelTo(Carbon::parse('2026-11-28T14:59:59Z'));
        $data = ['client_uuid' => (string) Str::uuid(), 'observed_at' => '2030-01-01T00:00:00Z'];
        $created = $this->postJson($url, $data)->assertCreated()
            ->assertJsonPath('plant_id', $plant->getKey())
            ->assertJsonPath('observed_at', '2026-11-28 23:59:59')
            ->assertJsonPath('pot_dryness', 'まだ湿っていた');

        $this->travelTo(Carbon::parse('2026-11-28T15:00:00Z'));
        $this->postJson($url, $data)->assertOk()->assertExactJson($created->json());
        $this->postJson($url, ['client_uuid' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('observed_at', '2026-11-29 00:00:00');
        $this->assertDatabaseCount('observations', 2);
        $this->assertDatabaseEmpty('work_logs');
    }

    public function test_foreign_and_non_orchid_plants_are_hidden_and_uuid_collisions_are_generic(): void
    {
        $plant = $this->plant();
        $data = ['client_uuid' => (string) Str::uuid()];
        $this->postJson($this->url($plant), $data)->assertCreated();
        $sameOwner = Plant::query()->create($plant->only(['user_id', 'zone_id', 'name', 'category']));
        $this->postJson($this->url($sameOwner), $data)->assertConflict();

        Observation::query()->where('client_uuid', $data['client_uuid'])->update(['pot_dryness' => '乾いた']);
        $this->postJson($this->url($plant), $data)->assertConflict();
        $otherOwnerPlant = $this->plant();
        $this->postJson($this->url($plant), $data)->assertNotFound();
        $this->postJson($this->url($otherOwnerPlant), $data)->assertConflict();
        $otherOwnerPlant->update(['category' => 'tomato']);
        $this->postJson($this->url($otherOwnerPlant), $data)->assertNotFound();
        $this->assertDatabaseCount('observations', 1);
    }

    public function test_the_database_rejects_duplicate_uuids(): void
    {
        $plant = $this->plant();
        $attributes = [
            'plant_id' => $plant->getKey(),
            'client_uuid' => (string) Str::uuid(),
            'observed_at' => '2026-11-28 15:00:00',
        ];
        Observation::query()->create($attributes);
        $this->expectException(UniqueConstraintViolationException::class);
        Observation::query()->create($attributes);
    }

    public function test_only_a_moisture_check_recovers_same_jst_day_growth(): void
    {
        Http::fake();
        $plant = $this->plant();
        $url = "/api/orchid/plants/{$plant->getKey()}/watering-proposal";
        $this->travelTo(Carbon::parse('2026-11-28T15:00:00Z'));
        Observation::query()->create([
            'plant_id' => $plant->getKey(), 'observed_at' => '2026-11-28 23:59:59', 'new_growth' => '生育中',
        ]);
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();
        self::assertContains('growth_stage', $this->getJson($url)->assertOk()->json('unconfirmed'));

        $this->travelTo(Carbon::parse('2026-11-28T15:00:02Z'));
        Observation::query()->create([
            'plant_id' => $plant->getKey(), 'observed_at' => '2026-11-29 00:00:01', 'new_growth' => '生育中',
        ]);
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();
        $proposal = $this->getJson($url)->assertOk()->assertJsonPath('action', '見送り')
            ->assertJsonPath('evidence.observation.record.new_growth', null);
        self::assertNotContains('growth_stage', $proposal->json('unconfirmed'));

        $this->travelTo(Carbon::parse('2026-11-28T15:00:03Z'));
        Observation::query()->create([
            'plant_id' => $plant->getKey(), 'observed_at' => '2026-11-29 00:00:03', 'flowering' => '開花',
        ]);
        self::assertContains('growth_stage', $this->getJson($url)->assertOk()->json('unconfirmed'));
    }

    public function test_manual_wet_observation_does_not_inherit_growth(): void
    {
        Http::fake();
        $plant = $this->plant();
        $this->travelTo(Carbon::parse('2026-11-28T01:00:00Z'));
        $this->observeGrowth($plant, '2026-11-28 09:58:00', '生育中');
        Observation::query()->create([
            'plant_id' => $plant->getKey(),
            'observed_at' => '2026-11-28 09:59:00',
            'pot_dryness' => 'まだ湿っていた',
        ]);

        $response = $this->getJson("/api/orchid/plants/{$plant->getKey()}/watering-proposal")->assertOk();
        self::assertContains('growth_stage', $response->json('unconfirmed'));
    }

    public function test_moisture_check_does_not_inherit_growth_from_another_plant(): void
    {
        Http::fake();
        $plant = $this->plant();
        $other = Plant::query()->create($plant->only(['user_id', 'zone_id', 'name', 'category']));
        $this->travelTo(Carbon::parse('2026-11-28T01:00:00Z'));
        $this->observeGrowth($other, '2026-11-28 09:59:00', '生育中');
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();

        $response = $this->getJson("/api/orchid/plants/{$plant->getKey()}/watering-proposal")->assertOk();
        self::assertContains('growth_stage', $response->json('unconfirmed'));
    }

    public function test_moisture_check_uses_the_most_recent_nonempty_growth(): void
    {
        Http::fake();
        $plant = $this->plant();
        $this->travelTo(Carbon::parse('2026-11-28T01:00:00Z'));
        $this->observeGrowth($plant, '2026-11-28 09:57:00', '不明');
        $this->observeGrowth($plant, '2026-11-28 09:58:00', '生育中');
        $this->observeGrowth($plant, '2026-11-28 09:59:00', ' ');
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();

        $response = $this->getJson("/api/orchid/plants/{$plant->getKey()}/watering-proposal")->assertOk();
        self::assertNotContains('growth_stage', $response->json('unconfirmed'));
    }

    public function test_uuid_collision_with_a_flowering_observation_returns_conflict(): void
    {
        $plant = $this->plant();
        $uuid = (string) Str::uuid();
        Observation::query()->create([
            'plant_id' => $plant->getKey(),
            'client_uuid' => $uuid,
            'observed_at' => '2026-11-28 09:59:00',
            'pot_dryness' => 'まだ湿っていた',
            'flowering' => '開花',
        ]);

        $this->postJson($this->url($plant), ['client_uuid' => $uuid])->assertConflict();
        $this->assertDatabaseCount('observations', 1);
    }

    public function test_moisture_check_locks_the_plant_before_inserting(): void
    {
        $plant = $this->plant();
        DB::enableQueryLog();
        try {
            $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $sql = implode("\n", $queries);
        self::assertMatchesRegularExpression('/select [^\n]+ from `plants` [^\n]+ for update\n[\s\S]*?insert into `observations`/', $sql);
    }

    private function observeGrowth(Plant $plant, string $observedAt, string $growth): void
    {
        Observation::query()->create([
            'plant_id' => $plant->getKey(),
            'observed_at' => $observedAt,
            'new_growth' => $growth,
        ]);
    }

    private function plant(): Plant
    {
        $owner = UserFactory::new()->create();
        $this->actingAs($owner);

        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '拠点']);
        $zone = Zone::query()->create(['user_id' => $owner->getKey(), 'site_id' => $site->getKey(), 'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);

        return Plant::query()->create([
            'user_id' => $owner->getKey(), 'zone_id' => $zone->getKey(), 'name' => '蘭', 'category' => 'phalaenopsis',
        ]);
    }

    private function url(Plant $plant): string
    {
        return "/api/orchid/plants/{$plant->getKey()}/moisture-checks";
    }
}
