<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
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
use Tests\TestCase;

final class FertilizingProposalTest extends TestCase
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

        $this->travelTo(Carbon::parse('2026-05-31 15:30:00', 'UTC'));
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
        $this->endpoint = "/api/orchid/plants/{$this->plant->getKey()}/fertilizing-proposal";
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
        $this->assertDatabaseEmpty('orchid_fertilizing_proposals');
    }

    public function test_history_validates_products_and_lengths_and_retries_are_idempotent(): void
    {
        $entry = [
            'worked_at' => '2026-05-30T15:00:00Z', 'product_key' => 'hyponex_orchid',
            'quantity' => '1mL/2L', 'client_uuid' => 'd2ceb25f-9f6e-4ef0-a647-389f880885d4',
        ];
        $record = $this->postJson($this->historyEndpoint(), $entry)->assertCreated()
            ->assertJsonPath('work_type', 'fertilizing')->assertJsonPath('worked_at', '2026-05-31 00:00:00');
        $this->postJson($this->historyEndpoint(), $entry)->assertOk()->assertJsonPath('id', $record->json('id'));
        $this->assertDatabaseCount('work_logs', 1);
        $this->postJson($this->historyEndpoint(), array_replace($entry, [
            'product_key' => 'unknown', 'quantity' => str_repeat('a', 101), 'memo' => str_repeat('a', 501),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['product_key', 'quantity', 'memo']);
        $this->postJson($this->historyEndpoint(), array_replace($entry, ['product_key' => 'other']))
            ->assertUnprocessable()->assertJsonValidationErrors('product_name');
        $this->postJson($this->historyEndpoint(), array_replace($entry, [
            'product_key' => 'other', 'product_name' => '持参品', 'client_uuid' => null,
        ]))->assertCreated()->assertJsonPath('product_name', '持参品');
        foreach (['tosho', 'nisshin', 'molcoat', 'hyponex_original', 'gaviota_neo'] as $key) {
            $this->postJson($this->historyEndpoint(), array_replace($entry, [
                'product_key' => $key, 'client_uuid' => null,
            ]))->assertCreated();
        }
        $this->getJson($this->historyEndpoint())->assertOk()->assertJsonCount(7, 'data');
    }

    public function test_latest_history_excludes_future_and_unrelated_records(): void
    {
        $this->log('2026-05-20');
        $record = $this->log('2026-05-25');
        $this->log('2026-06-01 00:31:00');
        $this->log('2026-06-01', attributes: ['work_type' => 'watering']);
        $this->log('2026-06-01', attributes: ['user_id' => UserFactory::new()->create()->getKey()]);
        $this->log('2026-06-01', attributes: ['loggable_id' => $this->plant->getKey() + 1]);
        $this->log('2026-06-01', attributes: ['loggable_type' => 'zone']);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.work_history.previous_fertilizing.id', $record->getKey())
            ->assertJsonPath('evidence.season.date_jst', '2026-06-01')
            ->assertJsonPath('evidence.product.dose.dilution', 2000)
            ->assertJsonPath('action', '次の水やり時に施肥')
            ->assertJsonPath('due_on', '2026-06-30');

        $before = DB::table('orchid_fertilizing_proposals')->value('calculated_at');
        $this->travelTo(Carbon::parse('2026-06-01 00:30:30', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk();
        $this->assertDatabaseCount('orchid_fertilizing_proposals', 1);
        $this->assertSame($before, DB::table('orchid_fertilizing_proposals')->value('calculated_at'));
    }

    public function test_season_precedes_product_and_frequency_uses_jst_dates(): void
    {
        $previous = $this->log('2026-09-24', 'hyponex_orchid');
        $this->travelTo(Carbon::parse('2026-09-29 15:00:00', 'UTC'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今回は見送り')
            ->assertJsonPath('due_on', '2026-10-01')->assertJsonPath('reasons.0.type', 'work_history');
        $this->travelTo(Carbon::parse('2026-09-30 15:00:00', 'UTC'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '今回は見送り')
            ->assertJsonPath('due_on', null)->assertJsonPath('reasons.0.type', 'season');
        $this->travelTo(Carbon::parse('2026-09-30', 'Asia/Tokyo'));
        $previous->update(['worked_at' => '2026-09-23']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '次の水やり時に施肥');
        $this->travelTo(Carbon::parse('2026-07-01', 'Asia/Tokyo'));
        $this->log('2026-06-24');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）')
            ->assertJsonPath('due_on', '2026-09-30');
    }

    public function test_repotting_boundaries_and_priority(): void
    {
        $this->log('2026-05-01', 'gaviota_neo');
        $this->log('2026-05-01', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        foreach ([13 => '今回は見送り', 14 => '確認', 20 => '確認', 21 => '次の水やり時に施肥', 22 => '次の水やり時に施肥'] as $days => $action) {
            $this->travelTo(Carbon::parse('2026-05-01', 'Asia/Tokyo')->addDays($days));
            $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', $action);
        }
    }

    public function test_coating_boundaries_and_known_pot_dose(): void
    {
        $this->plant->update(['pot_size' => '４号', 'growing_medium' => 'sphagnum']);
        $this->log('2025-06-10', 'molcoat');
        $this->log('2025-12-10', 'hyponex_original');
        $this->travelTo(Carbon::parse('2026-06-09', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('reasons.0.type', 'work_history');
        $this->travelTo(Carbon::parse('2026-06-10', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '次の水やり時に施肥');

        $this->log('2025-12-11', 'molcoat');
        foreach (['2026-06-10' => '今回は見送り', '2026-06-11' => '確認', '2026-06-12' => '確認'] as $date => $action) {
            $this->travelTo(Carbon::parse($date, 'Asia/Tokyo'));
            $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', $action)
                ->assertJsonPath('evidence.product.dose.grams', 1);
        }
        $this->plant->update(['pot_size' => '8号']);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
    }

    public function test_missing_inputs_and_unidentified_have_safe_fallback(): void
    {
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('evidence.work_history.previous_fertilizing', null)
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
        foreach ([null, 'hyponex_orchid', 'nisshin', 'other'] as $product) {
            if ($product !== null) {
                $this->log('2026-05-20', $product);
            }
            $this->plant->update(['category' => OrchidPlant::UNIDENTIFIED]);
            $unidentified = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')->json();
            $this->assertNotNull($unidentified['uncertainty']);
            $this->assertNull($unidentified['evidence']['guideline']['source']);
            $this->assertNull($unidentified['due_on']);
            $this->assertSame('未確認（容器の表示を確認）', $unidentified['evidence']['product']['dose']);
            $this->plant->update(['category' => 'other_orchid']);
            $this->assertSame($unidentified, $this->getJson($this->endpoint)->assertOk()->json());
        }
    }

    public function test_guidelines_cover_only_the_18_documented_categories(): void
    {
        $data = json_decode(file_get_contents(resource_path('data/orchid-fertilizing-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(array_values(array_diff(OrchidPlant::CATEGORIES, ['other_orchid'])), array_keys($data));
        foreach ($data as $guideline) {
            $this->assertNotEmpty($guideline['section']);
            $this->assertNotEmpty($guideline['sources']);
            $this->assertTrue($guideline['provisional']);
        }
    }

    private function historyEndpoint(): string
    {
        return "/api/orchid/plants/{$this->plant->getKey()}/fertilizations";
    }

    private function log(string $date, string $key = 'hyponex_orchid', array $attributes = []): WorkLog
    {
        return WorkLog::query()->create($attributes + [
            'user_id' => $this->owner->getKey(),
            'loggable_type' => 'plant',
            'loggable_id' => $this->plant->getKey(),
            'work_type' => 'fertilizing',
            'worked_at' => $date,
            'product_key' => $key,
        ]);
    }
}
