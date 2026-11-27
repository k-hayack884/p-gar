<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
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

final class MovementProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Site $site;

    private Zone $zone;

    private Plant $plant;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-27 10:00', 'Asia/Tokyo'));
        $this->owner = UserFactory::new()->create();
        $this->site = Site::query()->create(['user_id' => $this->owner->id, 'name' => '拠点']);
        $this->zone = $this->zone('outdoor_shade');
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->id, 'zone_id' => $this->zone->id,
            'category' => 'cattleya', 'name' => '蘭',
        ]);
        $this->endpoint = "/api/orchid/plants/{$this->plant->id}/movement-proposal";
        $this->actingAs($this->owner);
    }

    public function test_other_owners_and_other_plants_receive_404(): void
    {
        $this->actingAs(UserFactory::new()->create())->getJson($this->endpoint)->assertNotFound();
        $this->plant->update(['category' => 'tomato']);
        $this->actingAs($this->owner)->getJson($this->endpoint)->assertNotFound();
        $this->assertDatabaseEmpty('orchid_movement_proposals');
    }

    #[DataProvider('outdoorBoundaries')]
    public function test_outdoor_minimum_boundary(int|float $temperature, string $action, ?string $deadline): void
    {
        $this->forecast($temperature);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', $action)->assertJsonPath('due_on', $deadline)
            ->assertJsonPath('evidence.forecast.daily_minimum_c.2026-11-28', $temperature)
            ->assertJsonPath('evidence.guideline.minimum_c', 12)
            ->assertJsonPath('evidence.zone.exposure', 'outdoor_shade');
    }

    public static function outdoorBoundaries(): array
    {
        return [
            'below' => [11.9, '室内へ移動', '2026-11-28'],
            'equal' => [12, '今回は移動なし', null],
            'above' => [12.1, '今回は移動なし', null],
        ];
    }

    public function test_missing_forecast_and_unset_zone_are_reported(): void
    {
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('unconfirmed.0', '屋外の最低気温予報を確認してください。');

        $this->zone->update(['exposure' => null]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('unconfirmed.0', '置き場の環境を確認してください。');
    }

    public function test_outdoor_permission_requires_its_own_numeric_basis_and_includes_unranked_owned_zones(): void
    {
        $this->zone->update(['exposure' => 'indoor']);
        $shade = $this->zone('outdoor_shade');
        $sun = $this->zone('outdoor_part_sun');
        $foreign = UserFactory::new()->create();
        $foreignSite = Site::query()->create(['user_id' => $foreign->id, 'name' => '別の拠点']);
        $this->zone('outdoor_shade', $foreignSite);

        $this->forecast(14.9);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('unconfirmed.0', '室温の実測値を入力してください');
        $this->forecast(15);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '屋外へ移動してよい')
            ->assertJsonPath('due_on', null)
            ->assertJsonPath('destination_candidates', [
                $shade->only(['id', 'site_id', 'name', 'exposure']),
                $sun->only(['id', 'site_id', 'name', 'exposure']),
            ]);

        $this->plant->update(['category' => 'epidendrum']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('evidence.forecast', null)
            ->assertJsonPath('unconfirmed.1', '室温の実測値を入力してください');
    }

    public function test_empty_destinations_and_repeated_get_preserve_original_calculation(): void
    {
        $this->forecast(11);
        $result = $this->getJson($this->endpoint)->assertOk()->assertJsonCount(0, 'destination_candidates')
            ->assertJsonFragment(['type' => 'zone', 'text' => '条件に合う登録済みの置き場がありません。']);
        $this->travel(5)->minutes();
        $this->getJson($this->endpoint)->assertOk()->assertExactJson($result->json());
        $this->assertDatabaseCount('orchid_movement_proposals', 1);

        $destination = $this->zone('indoor');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('destination_candidates.0.id', $destination->id);
        $this->assertDatabaseCount('orchid_movement_proposals', 2);
    }

    public function test_unidentified_matches_other_orchid_with_uncertainty(): void
    {
        foreach (['outdoor_shade', 'indoor', null] as $exposure) {
            $this->zone->update(['exposure' => $exposure]);
            $this->forecast(8);
            $this->plant->update(['category' => 'other_orchid']);
            $result = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認');
            $this->assertNotNull($result->json('uncertainty'));

            $this->plant->update(['category' => OrchidPlant::UNIDENTIFIED]);
            $this->getJson($this->endpoint)->assertOk()->assertExactJson($result->json());
        }
    }

    public function test_guidelines_only_contain_the_eighteen_documented_categories(): void
    {
        $data = json_decode(file_get_contents(resource_path('data/orchid-movement-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(18, $data);
        $this->assertEqualsCanonicalizing(array_diff(OrchidPlant::CATEGORIES, ['other_orchid']), array_keys($data));
        foreach ($data as $entry) {
            $this->assertNotEmpty($entry['section']);
            $this->assertNotEmpty($entry['sources']);
            $this->assertTrue($entry['provisional']);
        }
    }

    private function zone(string $exposure, ?Site $site = null): Zone
    {
        $site ??= $this->site;

        return Zone::query()->create([
            'user_id' => $site->user_id, 'site_id' => $site->id, 'name' => $exposure,
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => $exposure,
        ]);
    }

    private function forecast(float $temperature): void
    {
        DB::table('site_weather_forecasts')->updateOrInsert(['site_id' => $this->site->id], [
            'last_success_at' => now('Asia/Tokyo'),
            'hourly' => json_encode([
                ['time' => '2026-11-27T09:00', 'temperature_2m' => 1],
                ['time' => '2026-11-27T10:00', 'temperature_2m' => 20],
                ['time' => '2026-11-28T01:00', 'temperature_2m' => $temperature],
                ['time' => '2026-11-28T02:00', 'temperature_2m' => 21],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
