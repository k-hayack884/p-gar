<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WateringRecordTest extends TestCase
{
    use RefreshDatabase;

    private function plant(): Plant
    {
        $user = UserFactory::new()->create();
        $this->actingAs($user);
        $site = Site::query()->create(['user_id' => $user->id, 'name' => 'site']);
        $zone = Zone::query()->create(['user_id' => $user->id, 'site_id' => $site->id, 'name' => 'zone', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE]);
        return Plant::query()->create(['user_id' => $user->id, 'zone_id' => $zone->id, 'name' => 'orchid', 'category' => 'phalaenopsis']);
    }

    private function url(Plant $plant): string
    {
        return "/api/orchid/plants/{$plant->id}/waterings";
    }

    public function test_auth_scope_and_validation(): void
    {
        $this->postJson('/api/orchid/plants/1/waterings', [])->assertUnauthorized();
        $plant = $this->plant();
        $payload = ['worked_at' => '2026-11-24T15:00:00Z', 'client_uuid' => (string) Str::uuid()];
        $this->postJson($this->url($plant), [])->assertUnprocessable()->assertJsonValidationErrors(['worked_at', 'client_uuid']);
        foreach (['2026-11-24', '2026-11-24 12:00:00', 'bad'] as $date) {
            $this->postJson($this->url($plant), ['worked_at' => $date, 'client_uuid' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['worked_at', 'client_uuid']);
        }
        $this->actingAs(UserFactory::new()->create())->postJson($this->url($plant), [])->assertNotFound();
        $other = $this->plant();
        $other->update(['category' => 'tomato']);
        $this->postJson($this->url($other), $payload)->assertNotFound();
    }

    public function test_creation_replay_jst_boundary_and_conflicts(): void
    {
        $plant = $this->plant();
        $uuid = (string) Str::uuid();
        $payload = ['worked_at' => '2026-11-24T15:00:00Z', 'client_uuid' => $uuid];
        $created = $this->postJson($this->url($plant), $payload)->assertCreated()->assertJsonPath('worked_at', '2026-11-25 00:00:00')->assertJsonPath('work_type', 'watering');
        $this->postJson($this->url($plant), ['worked_at' => '2026-11-25T09:00:00+09:00', 'client_uuid' => $uuid])->assertConflict();
        $this->postJson($this->url($plant), ['worked_at' => '2026-11-25T00:00:00+09:00', 'client_uuid' => $uuid])->assertOk()->assertExactJson($created->json());
        $other = Plant::query()->create($plant->only(['user_id', 'zone_id', 'name', 'category']));
        $this->postJson($this->url($other), $payload)->assertConflict()->assertJsonMissing(['client_uuid' => $uuid]);
        WorkLog::query()->where('client_uuid', $uuid)->update(['work_type' => 'fertilizing']);
        $this->postJson($this->url($plant), $payload)->assertConflict()->assertJsonMissing(['client_uuid' => $uuid]);
        $foreign = $this->plant();
        $this->postJson($this->url($foreign), $payload)->assertConflict()->assertJsonMissing(['client_uuid' => $uuid]);
        $this->actingAs(\App\Infrastructure\Models\User::query()->findOrFail($plant->user_id));
        $this->postJson($this->url($plant), ['worked_at' => '2026-11-24T14:59:59Z', 'client_uuid' => (string) Str::uuid()])->assertCreated()->assertJsonPath('worked_at', '2026-11-24 23:59:59');
        $this->assertDatabaseCount('work_logs', 2);
    }

    public function test_uuid_constraint_prevents_duplicate_writes(): void
    {
        $plant = $this->plant();
        $data = ['user_id' => $plant->user_id, 'loggable_type' => 'plant', 'loggable_id' => $plant->id, 'work_type' => 'watering', 'worked_at' => '2026-11-25 00:00:00', 'client_uuid' => (string) Str::uuid()];
        WorkLog::query()->create($data);
        $this->expectException(UniqueConstraintViolationException::class);
        WorkLog::query()->create($data);
    }

    public function test_proposal_and_list_recalculate_after_recording(): void
    {
        Http::fake();
        $this->travelTo(Carbon::parse('2026-11-25 01:30:00', 'Asia/Tokyo'));
        $plant = $this->plant();
        $url = "/api/orchid/plants/{$plant->id}/watering-proposal";
        $before = $this->getJson($url)->assertOk()->json();
        $beforeList = $this->getJson('/api/orchid/care-proposals')->assertOk()->json('items.0.proposals.watering');
        $this->postJson($this->url($plant), ['worked_at' => '2026-11-25T01:20:00+09:00', 'client_uuid' => (string) Str::uuid()])->assertCreated();
        $after = $this->getJson($url)->assertOk()->json();
        $afterList = $this->getJson('/api/orchid/care-proposals')->assertOk()->json('items.0.proposals.watering');
        self::assertNotSame($before, $after);
        self::assertNotSame($beforeList, $afterList);
        unset($afterList['urgency']);
        $after['next_check_on'] ??= null;
        self::assertSame($after, $afterList);
    }
}
