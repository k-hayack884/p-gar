<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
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
            ->assertJsonPath('evidence.observation.record', null)
            ->assertJsonPath('evidence.work_history.previous_repotting_at', null);
        foreach (['previous_repotting', 'new_root_growth', 'root_crowding', 'flowering', 'medium_degradation'] as $field) {
            $this->assertContains($field, $first->json('unconfirmed'));
        }
        $this->getJson($this->endpoint)->assertExactJson($first->json());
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
            ->assertJsonPath('evidence.guideline.source', null)->assertJsonFragment(['category_guideline'])
            ->assertJsonPath('reasons.0.type', 'observation');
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

    private function historyEndpoint(): string
    {
        return "/api/orchid/plants/{$this->plant->getKey()}/repottings";
    }
}
