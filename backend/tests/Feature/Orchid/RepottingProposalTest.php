<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RepottingProposalTest extends TestCase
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
        $this->endpoint = "/api/orchid/plants/{$this->plant->getKey()}/repotting-proposal";
        $this->actingAs($this->owner);
    }

    public function test_all_endpoints_reject_foreign_and_non_orchid_plants(): void
    {
        foreach ([UserFactory::new()->create(), $this->owner] as $index => $user) {
            if ($index === 1) {
                $this->plant->update(['category' => 'tomato']);
            }
            $this->actingAs($user)->getJson($this->endpoint)->assertNotFound();
            $this->getJson($this->historyEndpoint())->assertNotFound();
            $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24'])->assertNotFound();
        }
        $this->assertDatabaseEmpty('work_logs');
        $this->assertDatabaseEmpty('orchid_repotting_proposals');
    }

    public function test_history_retries_are_idempotent_and_latest_non_future_repotting_is_used(): void
    {
        $entry = ['worked_at' => '2026-11-24T15:30:00Z', 'client_uuid' => 'd2ceb25f-9f6e-4ef0-a647-389f880885d4'];
        $record = $this->postJson($this->historyEndpoint(), $entry)->assertCreated()
            ->assertJsonPath('work_type', 'repotting')->assertJsonPath('worked_at', '2026-11-25 00:30:00');
        $this->postJson($this->historyEndpoint(), $entry)->assertOk()->assertJsonPath('id', $record->json('id'));
        $this->assertDatabaseCount('work_logs', 1);

        foreach (['2026-11-20', '2026-11-25 01:31:00'] as $date) {
            $this->postJson($this->historyEndpoint(), ['worked_at' => $date])->assertCreated();
        }
        $this->getJson($this->historyEndpoint())->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.work_history.previous_repotting_id', $record->json('id'))
            ->assertJsonPath('evidence.work_history.previous_repotting_at', '2026-11-25 00:30:00');
    }

    public function test_jst_confirmation_evidence_and_idempotent_saving_without_observations(): void
    {
        $first = $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('due_on', '2026-11-25')
            ->assertJsonPath('status', '経過観察')
            ->assertJsonPath('evidence.season.month_jst', 11)
            ->assertJsonPath('evidence.guideline.source.provisional', true)
            ->assertJsonPath('evidence.guideline.source.section', 'コチョウラン')
            ->assertJsonPath('evidence.guideline.status', '暫定案')
            ->assertJsonPath('reasons.1.type', 'guideline')
            ->assertJsonPath('uncertainty', null)
            ->assertJsonStructure(['evidence' => [
                'guideline' => ['category', 'status', 'source'], 'observation' => ['record', 'used', 'fields'],
                'work_history' => ['previous_repotting_id', 'previous_repotting_at'], 'season' => ['date_jst', 'month_jst'],
            ]])
            ->assertJsonPath('evidence.observation.record', null)
            ->assertJsonPath('evidence.work_history.previous_repotting_at', null);
        foreach (['previous_repotting', 'new_root_growth', 'root_crowding', 'root_damage', 'flowering', 'medium_degradation'] as $field) {
            $this->assertContains($field, $first->json('unconfirmed'));
        }
        $calculatedAt = DB::table('orchid_repotting_proposals')->value('calculated_at');
        $this->assertSame('2026-11-25 01:30:00', $calculatedAt);
        $this->travel(1)->minutes();
        $this->getJson($this->endpoint)->assertExactJson($first->json());
        $this->assertSame($calculatedAt, DB::table('orchid_repotting_proposals')->value('calculated_at'));
        $this->assertDatabaseCount('orchid_repotting_proposals', 1);
        Http::assertNothingSent();
    }

    public function test_flowering_defers_repotting_and_new_root_growth_can_indicate_timing(): void
    {
        $this->plant->update(['category' => 'cattleya']);
        $observation = Observation::query()->create([
            'plant_id' => $this->plant->getKey(), 'observed_at' => '2026-11-25 01:00:00',
            'new_growth' => '新根が伸びている', 'flowering' => '開花中', 'medium_degradation' => '劣化あり',
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察');
        $observation->update(['flowering' => null]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        $observation->update(['flowering' => '花後']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '適期');
        $observation->update(['medium_degradation' => '劣化なし']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        $observation->update(['new_growth' => '新根の動きなし', 'medium_degradation' => '劣化あり']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        $observation->update(['medium_degradation' => '劣化なし']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察');

        $observation->update(['medium_degradation' => '劣化あり']);
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-25 01:10:00'])->assertCreated();
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察')
            ->assertJsonPath('evidence.observation.used', false);
    }

    public function test_general_and_unidentified_plants_share_output_without_nobile_guidance(): void
    {
        $this->plant->update(['category' => 'dendrobium_nobile']);
        Observation::query()->create([
            'plant_id' => $this->plant->getKey(), 'observed_at' => '2026-11-25 01:00:00',
            'flowering' => '花後', 'medium_degradation' => '劣化あり',
        ]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('evidence.guideline.category', 'dendrobium_nobile')
            ->assertJsonPath('evidence.guideline.source.section', 'デンドロビウム・ノビル系')
            ->assertJsonPath('reasons.0.type', 'guideline');
        $this->plant->update(['category' => 'other_orchid']);
        $general = $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.guideline.source', null)
            ->assertJsonPath('evidence.guideline.status', '未確認')->assertJsonFragment(['category_guideline'])
            ->assertJsonPath('reasons.0.type', 'observation');
        $this->assertIsString($general->json('uncertainty'));
        $this->assertStringContainsString('基準は無い', $general->json('uncertainty'));
        $this->plant->update(['category' => 'unidentified']);
        $this->getJson($this->endpoint)->assertExactJson($general->json());
    }

    public function test_guidelines_cover_the_eighteen_sourced_categories(): void
    {
        $guidelines = json_decode(file_get_contents(resource_path('data/orchid-repotting-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(array_values(array_diff(OrchidPlant::CATEGORIES, ['other_orchid'])), array_keys($guidelines));
        foreach ($guidelines as $guideline) {
            $this->assertTrue($guideline['provisional']);
            $this->assertNotEmpty($guideline['section']);
            $this->assertNotEmpty($guideline['sources']);
            $this->assertNotEmpty($guideline['repotting']);
            $this->assertNotEmpty($guideline['timing']);
            $this->assertNotEmpty($guideline['cycle']);
        }
    }

    public function test_phalaenopsis_repotting_guideline_preserves_reviewed_values(): void
    {
        $guidelines = json_decode(file_get_contents(resource_path('data/orchid-repotting-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('花後、最低気温15℃以上となる5〜6月（別例は5〜7月）', $guidelines['phalaenopsis']['timing']);
        $this->assertSame(['https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003086.html', 'https://www.agris.or.jp/agriculture/garden/flower/kochoran.html'], $guidelines['phalaenopsis']['sources']);
        $this->assertSame('花後、最低気温15℃以上となる5〜6月が目安。水ゴケの傷みや鉢が小さくなった時に行う。JAあいち知多は5〜7月を例示。', $guidelines['phalaenopsis']['repotting']);
        $this->assertSame('洋ランのカテゴリ別栽培基準（試作）', $guidelines['phalaenopsis']['document']);
    }

    public function test_observations_are_scoped_to_the_plant_and_ordered_by_time_then_id(): void
    {
        $foreign = UserFactory::new()->create();
        foreach ([$foreign, $this->owner] as $owner) {
            $other = Plant::query()->create([
                'user_id' => $owner->getKey(), 'zone_id' => $this->zone->getKey(),
                'name' => '別の株', 'category' => 'cattleya',
            ]);
            $this->observe('2026-11-25 01:25:00', ['flowering' => '開花中'], $other);
        }

        $this->observe('2026-11-25 01:31:00', ['flowering' => '開花中']);
        $this->observe('2026-11-25 01:10:00', ['flowering' => '開花中']);
        $winner = $this->observe('2026-11-25 01:10:00', ['flowering' => '花後']);
        $this->observe('2026-11-25 01:00:00', ['flowering' => '開花中']);

        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.observation.record.id', $winner->getKey())
            ->assertJsonPath('evidence.observation.fields.flowering.id', $winner->getKey())
            ->assertJsonPath('evidence.observation.fields.flowering.value', '花後');
    }

    public function test_fields_use_independent_observation_dates_after_repotting(): void
    {
        $this->plant->update(['category' => 'cattleya']);
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24 08:00:00'])->assertCreated();
        $this->observe('2026-11-24 08:00:00', ['flowering' => '花後']);
        $degradation = $this->observe('2026-11-24 09:00:00', ['medium_degradation' => '　劣化あり　']);
        $this->observe('2026-11-25 00:00:00', ['new_growth' => '新根が出始めた']);
        $latest = $this->observe('2026-11-25 01:00:00', ['pot_dryness' => '乾いた']);
        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備')
            ->assertJsonPath('evidence.observation.record.id', $latest->getKey())
            ->assertJsonPath('evidence.observation.fields.medium_degradation.id', $degradation->getKey())
            ->assertJsonPath('evidence.observation.fields.medium_degradation.observed_at', '2026-11-24 09:00:00')
            ->assertJsonPath('evidence.observation.fields.new_growth.observed_at', '2026-11-25 00:00:00')
            ->assertJsonMissingPath('evidence.observation.fields.flowering');
        $this->assertStringContainsString('2026-11-24 09:00:00', implode(' ', array_column($response->json('reasons'), 'text')));
    }

    public function test_history_and_proposal_ignore_logs_outside_the_repotting_scope(): void
    {
        $valid = $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-20'])->assertCreated();
        foreach ([
            ['user_id' => UserFactory::new()->create()->getKey()],
            ['work_type' => 'watering'],
            ['loggable_type' => 'zone'],
        ] as $override) {
            $this->createLog($override);
        }
        $this->getJson($this->historyEndpoint())->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $valid->json('id'));
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.work_history.previous_repotting_id', $valid->json('id'));
    }

    public function test_history_orders_repotting_from_newest_to_oldest(): void
    {
        $newer = $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-22'])->assertCreated();
        $older = $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-21'])->assertCreated();

        $this->getJson($this->historyEndpoint())->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newer->json('id'))
            ->assertJsonPath('data.1.id', $older->json('id'));
    }

    public function test_uuid_collision_outside_repotting_scope_returns_conflict_without_leaking_memo(): void
    {
        $other = Plant::query()->create([
            'user_id' => $this->owner->getKey(), 'zone_id' => $this->zone->getKey(),
            'name' => '別の株', 'category' => 'cattleya',
        ]);
        foreach ([
            ['user_id' => UserFactory::new()->create()->getKey()],
            ['loggable_id' => $other->getKey()],
            ['work_type' => 'watering'],
        ] as $override) {
            $uuid = (string) Str::uuid();
            $this->createLog($override + ['client_uuid' => $uuid]);
            $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24', 'client_uuid' => $uuid])
                ->assertConflict()->assertDontSee('非公開メモ');
        }
        $this->assertDatabaseCount('work_logs', 3);
    }

    public function test_memo_is_limited_to_five_hundred_characters(): void
    {
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24', 'memo' => str_repeat('蘭', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('memo');
        $this->assertDatabaseEmpty('work_logs');
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24', 'memo' => str_repeat('蘭', 500)])
            ->assertCreated();
    }

    public function test_exceeded_sourced_cycle_is_preparation_unless_flowering(): void
    {
        $this->plant->update(['category' => 'cattleya']);
        $this->travelTo(Carbon::parse('2024-01-01 12:00:00', 'Asia/Tokyo'));
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2024-01-01'])->assertCreated();
        $this->travelTo(Carbon::parse('2026-11-25 01:30:00', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察');

        $this->travelTo(Carbon::parse('2027-01-02', 'Asia/Tokyo'));
        $overdue = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        $reason = collect($overdue->json('reasons'))->firstWhere('sources', $overdue->json('evidence.guideline.source.sources'));
        $this->assertNotEmpty($reason['sources']);
        $this->assertStringContainsString('2〜3年に1回', $reason['text']);
        $this->assertStringContainsString('鉢詰まり', $reason['text']);

        $this->plant->update(['category' => 'phalaenopsis']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察');
        $this->plant->update(['category' => 'cattleya']);
        $this->observe('2027-01-01 10:00:00', ['flowering' => '開花中']);
        $flowering = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '経過観察');
        $this->assertSame([], array_column($flowering->json('reasons'), 'sources'));
    }

    public function test_cycle_expires_after_the_jst_anniversary_instant(): void
    {
        $this->plant->update(['category' => 'cattleya']);
        $this->travelTo(Carbon::parse('2024-01-01 12:00:00', 'Asia/Tokyo'));
        $this->postJson($this->historyEndpoint(), ['worked_at' => '2024-01-01'])->assertCreated();

        foreach ([
            '2026-12-31 00:00:00' => '経過観察',
            '2027-01-01 00:00:00' => '経過観察',
            '2027-01-01 00:00:01' => '準備',
        ] as $time => $status) {
            $this->travelTo(Carbon::parse($time, 'Asia/Tokyo'));
            $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', $status);
        }
    }

    public function test_missing_medium_is_only_unconfirmed_for_furan(): void
    {
        $this->plant->update(['category' => 'cattleya', 'growing_medium' => null]);
        $response = $this->getJson($this->endpoint)->assertOk();

        $this->assertNotContains('growing_medium', $response->json('unconfirmed'));
    }

    public function test_furan_medium_and_zygopetalum_root_growth_have_distinct_rules(): void
    {
        $this->plant->update(['category' => 'furan']);
        $observation = $this->observe('2026-11-25 01:00:00', [
            'new_growth' => '新根が出始めた', 'flowering' => '開花していない', 'medium_degradation' => '傷んでいる',
        ]);
        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        $this->assertContains('growing_medium', $response->json('unconfirmed'));
        $this->plant->update(['growing_medium' => 'sphagnum']);
        $response = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '適期');
        $this->assertNotContains('growing_medium', $response->json('unconfirmed'));

        $this->plant->update(['category' => 'zygopetalum']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備');
        foreach (['　劣化なし　', '　劣化していない　'] as $term) {
            $observation->update(['medium_degradation' => $term]);
            $response = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '準備')
                ->assertJsonPath('reasons.0.type', 'guideline');
            $this->assertNotContains('medium_degradation', $response->json('unconfirmed'));
        }
    }

    private function observe(string $date, array $fields, ?Plant $plant = null): Observation
    {
        return Observation::query()->create([
            'plant_id' => ($plant ?? $this->plant)->getKey(),
            'observed_at' => $date,
        ] + $fields);
    }

    private function createLog(array $attributes): void
    {
        WorkLog::query()->create($attributes + [
            'user_id' => $this->owner->getKey(),
            'loggable_type' => 'plant',
            'loggable_id' => $this->plant->getKey(),
            'work_type' => 'repotting',
            'worked_at' => '2026-11-24 19:00:00',
            'memo' => '非公開メモ',
        ]);
    }

    private function historyEndpoint(): string
    {
        return "/api/orchid/plants/{$this->plant->getKey()}/repottings";
    }
}
