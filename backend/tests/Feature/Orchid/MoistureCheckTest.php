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
            ->assertJsonPath('plant_id', $plant->id)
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
            'plant_id' => $plant->id,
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
        $url = "/api/orchid/plants/{$plant->id}/watering-proposal";
        $this->travelTo(Carbon::parse('2026-11-28T15:00:00Z'));
        Observation::query()->create([
            'plant_id' => $plant->id, 'observed_at' => '2026-11-28 23:59:59', 'new_growth' => '生育中',
        ]);
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();
        self::assertContains('growth_stage', $this->getJson($url)->assertOk()->json('unconfirmed'));

        $this->travelTo(Carbon::parse('2026-11-28T15:00:02Z'));
        Observation::query()->create([
            'plant_id' => $plant->id, 'observed_at' => '2026-11-29 00:00:01', 'new_growth' => '生育中',
        ]);
        $this->postJson($this->url($plant), ['client_uuid' => (string) Str::uuid()])->assertCreated();
        $proposal = $this->getJson($url)->assertOk()->assertJsonPath('action', '見送り')
            ->assertJsonPath('evidence.observation.record.new_growth', null);
        self::assertNotContains('growth_stage', $proposal->json('unconfirmed'));

        $this->travelTo(Carbon::parse('2026-11-28T15:00:03Z'));
        Observation::query()->create([
            'plant_id' => $plant->id, 'observed_at' => '2026-11-29 00:00:03', 'flowering' => '開花',
        ]);
        self::assertContains('growth_stage', $this->getJson($url)->assertOk()->json('unconfirmed'));
    }

    private function plant(): Plant
    {
        $owner = UserFactory::new()->create();
        $this->actingAs($owner);

        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);
        $zone = Zone::query()->create(['user_id' => $owner->id, 'site_id' => $site->id, 'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);

        return Plant::query()->create([
            'user_id' => $owner->id, 'zone_id' => $zone->id, 'name' => '蘭', 'category' => 'phalaenopsis',
        ]);
    }

    private function url(Plant $plant): string
    {
        return "/api/orchid/plants/{$plant->id}/moisture-checks";
    }
}
