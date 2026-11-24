<?php

namespace Tests\Feature\Orchid;

use App\Domain\Repositories\ZoneRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Orchid\ZoneController;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ZoneApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/test/orchid/zones';

    private User $owner;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Route::post(self::ENDPOINT, [ZoneController::class, 'store'])->middleware('auth:sanctum');
        $this->owner = UserFactory::new()->create();
        $this->site = Site::query()->create(['user_id' => $this->owner->id, 'name' => '拠点']);
    }

    #[DataProvider('validEnvironments')]
    public function test_it_persists_environment(string $exposure, string $rain, int $shade, string $wind): void
    {
        $environment = [
            'exposure' => $exposure,
            'rain_exposure' => $rain,
            'shade_percentage' => $shade,
            'wind_exposure' => $wind,
        ];

        $response = $this->actingAs($this->owner)->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id,
            'name' => '窓辺',
            'cultivation_type' => 'ignored',
        ] + $environment)->assertCreated()
            ->assertJsonPath('shade_percentage', $shade);

        $this->assertDatabaseHas('zones', [
            'id' => $response->json('id'),
            'user_id' => $this->owner->id,
            'site_id' => $this->site->id,
            'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ] + $environment);
    }

    public static function validEnvironments(): array
    {
        return [
            ['indoor', 'sheltered', 0, 'fan'],
            ['outdoor_shade', 'exposed', 5, 'weak'],
            ['outdoor_part_sun', 'exposed', 90, 'strong'],
        ];
    }

    public function test_it_accepts_an_unset_environment_and_legacy_rows_default_to_null(): void
    {
        $legacy = Zone::query()->create([
            'name' => '既存の置き場',
            'site_id' => $this->site->id,
            'user_id' => $this->owner->id,
            'cultivation_type' => 'legacy',
        ]);

        $response = $this->actingAs($this->owner)->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id,
            'name' => '窓辺',
        ])->assertCreated();

        $unset = ['exposure' => null, 'rain_exposure' => null, 'shade_percentage' => null, 'wind_exposure' => null];
        $response->assertJson($unset);
        $this->assertDatabaseHas('zones', ['id' => $response->json('id')] + $unset);
        $this->assertDatabaseHas('zones', ['id' => $legacy->id, 'cultivation_type' => 'legacy'] + $unset);
    }

    #[DataProvider('invalidEnvironments')]
    public function test_it_rejects_invalid_environment(string $field, mixed $value): void
    {
        $this->actingAs($this->owner)->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id,
            'name' => '窓辺',
            $field => $value,
        ], [], JSON_PRESERVE_ZERO_FRACTION)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('zones', 0);
    }

    public static function invalidEnvironments(): array
    {
        return [
            ['shade_percentage', -5],
            ['shade_percentage', 1],
            ['shade_percentage', 5.0],
            ['shade_percentage', 85.5],
            ['shade_percentage', 95],
            ['shade_percentage', 100],
            ['exposure', 'outdoor'],
            ['rain_exposure', 'sometimes'],
            ['wind_exposure', 'none'],
        ];
    }

    public function test_it_rejects_a_site_owned_by_another_user_and_a_missing_site(): void
    {
        $other = UserFactory::new()->create();

        $this->actingAs($other)->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id,
            'name' => '窓辺',
            'user_id' => $this->owner->id,
        ])->assertNotFound();

        $this->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id + 1,
            'name' => '窓辺',
        ])->assertNotFound();

        $this->assertDatabaseCount('zones', 0);
    }

    public function test_existing_zone_scope_rejects_another_owner(): void
    {
        $response = $this->actingAs($this->owner)->postJson(self::ENDPOINT, [
            'site_id' => $this->site->id,
            'name' => '窓辺',
        ])->assertCreated();

        $other = UserFactory::new()->create();
        $zones = app(ZoneRepositoryInterface::class);
        $this->assertTrue($zones->existsInScope(new UserId($this->owner->id), $response->json('id')));
        $this->assertFalse($zones->existsInScope(new UserId($other->id), $response->json('id')));
    }
}
