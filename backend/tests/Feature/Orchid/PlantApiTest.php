<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Http\Controllers\Orchid\PlantController;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PlantApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/test/orchid/plants';

    private User $owner;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::post(self::ENDPOINT, [PlantController::class, 'store']);
            Route::get(self::ENDPOINT, [PlantController::class, 'search']);
            Route::patch(self::ENDPOINT.'/{plantId}/identity', [PlantController::class, 'identify'])->whereNumber('plantId');
        });

        $this->owner = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $this->owner->id, 'name' => '拠点']);
        $this->zone = Zone::query()->create([
            'user_id' => $this->owner->id,
            'site_id' => $site->id,
            'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
    }

    public function test_it_registers_the_original_label_and_searches_equivalent_names(): void
    {
        $label = '  Den. nobile  ';
        $this->actingAs($this->owner)->postJson(self::ENDPOINT, $this->payload() + [
            'purchase_label' => $label,
            'scientific_name' => 'Dendrobium nobile',
            'hybrid_name' => 'Den. Spring Dream',
            'cultivation_group' => '栽培系統A',
            'aliases' => ['セッコク属の別名'],
        ])->assertCreated()->assertJsonPath('purchase_label', $label);

        foreach (['Den. nobile', 'DENDROBIUM NOBILE', 'Den. Spring Dream', '栽培系統A', 'セッコク属の別名'] as $name) {
            $this->getJson(self::ENDPOINT.'?q='.rawurlencode($name))
                ->assertOk()->assertJsonCount(1)->assertJsonPath('0.purchase_label', $label);
        }
    }

    public function test_identification_keeps_the_same_plant_and_existing_references(): void
    {
        $label = 'デンドロビューム（詳細不明）';
        $id = $this->actingAs($this->owner)->postJson(self::ENDPOINT, $this->payload() + ['purchase_label' => $label])
            ->assertCreated()->assertJsonPath('category', OrchidPlant::UNIDENTIFIED)->json('id');

        $photo = [
            'user_id' => $this->owner->id,
            'imageable_type' => (new Plant)->getMorphClass(),
            'imageable_id' => $id,
            'path' => 'original.jpg',
            'thumbnail_path' => 'thumbnail.jpg',
            'taken_at' => '2026-11-24 00:00:00',
        ];
        $log = [
            'user_id' => $this->owner->id,
            'loggable_type' => (new Plant)->getMorphClass(),
            'loggable_id' => $id,
            'worked_at' => '2026-11-24 00:00:00',
            'work_type' => 'watering',
        ];
        DB::table('photos')->insert($photo);
        DB::table('work_logs')->insert($log);

        $this->patchJson(self::ENDPOINT.'/'.$id.'/identity', [
            'category' => 'dendrobium_nobile',
            'scientific_name' => 'Dendrobium nobile',
        ])->assertOk()->assertJsonPath('id', $id)
            ->assertJsonPath('purchase_label', $label)
            ->assertJsonPath('category', 'dendrobium_nobile')
            ->assertJsonPath('status', 'active');

        $this->assertDatabaseCount('plants', 1);
        $this->assertDatabaseHas('photos', $photo);
        $this->assertDatabaseHas('work_logs', $log);
    }

    public function test_identification_replaces_the_previous_search_name(): void
    {
        $previousName = 'Dendrobium moniliforme';
        $newName = 'Dendrobium nobile';
        $id = $this->actingAs($this->owner)
            ->postJson(self::ENDPOINT, $this->payload() + ['scientific_name' => $previousName])
            ->assertCreated()->json('id');
        $this->getJson(self::ENDPOINT.'?q='.rawurlencode($previousName))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);

        $this->patchJson(self::ENDPOINT.'/'.$id.'/identity', [
            'category' => 'dendrobium_nobile',
            'scientific_name' => $newName,
        ])->assertOk();

        $this->getJson(self::ENDPOINT.'?q='.rawurlencode($previousName))
            ->assertOk()->assertExactJson([]);
        $this->getJson(self::ENDPOINT.'?q='.rawurlencode($newName))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);
    }

    public function test_it_accepts_all_categories_and_preserves_free_entries(): void
    {
        $this->actingAs($this->owner);
        $this->assertCount(19, OrchidPlant::CATEGORIES);
        foreach (OrchidPlant::CATEGORIES as $category) {
            $this->postJson(self::ENDPOINT, $this->payload() + ['category' => $category])
                ->assertCreated()->assertJsonPath('category', $category);
        }

        $this->postJson(self::ENDPOINT, $this->payload() + [
            'purchase_label' => 'リスト外のラベル', 'variety' => 'リスト外の品種',
        ])->assertCreated()->assertJsonPath('variety', 'リスト外の品種')
            ->assertJsonPath('category', OrchidPlant::UNIDENTIFIED);
    }

    public function test_it_records_cork_and_sphagnum_separately_from_pot_size_and_mixtures(): void
    {
        $this->actingAs($this->owner)->postJson(self::ENDPOINT, $this->payload() + [
            'pot_type' => 'cork_mount',
            'pot_size' => '10 cm',
            'growing_medium' => 'sphagnum',
            'mixed_media' => ['bark_chips', 'orchid_mix'],
        ])->assertCreated()->assertJsonPath('pot_type', 'cork_mount')
            ->assertJsonPath('pot_size', '10 cm')->assertJsonPath('growing_medium', 'sphagnum')
            ->assertJsonPath('mixed_media', ['bark_chips', 'orchid_mix']);
    }

    public function test_it_rejects_cross_owner_access(): void
    {
        $id = $this->actingAs($this->owner)->postJson(self::ENDPOINT, $this->payload())
            ->assertCreated()->json('id');

        $this->actingAs(UserFactory::new()->create());
        $this->postJson(self::ENDPOINT, $this->payload())->assertNotFound();
        $this->patchJson(self::ENDPOINT.'/'.$id.'/identity', ['category' => 'vanda'])->assertNotFound();
        $this->getJson(self::ENDPOINT.'?q=Labeled')->assertOk()->assertExactJson([]);
    }

    public function test_it_rejects_invalid_registration_and_search_inputs(): void
    {
        $this->actingAs($this->owner)->postJson(self::ENDPOINT, $this->payload() + [
            'category' => OrchidPlant::UNIDENTIFIED,
            'pot_type' => 'unknown',
            'growing_medium' => 'unknown',
            'mixed_media' => ['none'],
            'aliases' => ['key' => 'value'],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'category', 'pot_type', 'growing_medium', 'mixed_media.0', 'aliases',
        ]);

        $this->getJson(self::ENDPOINT)->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    /** @return array{zone_id: int, name: string} */
    private function payload(): array
    {
        return ['zone_id' => (int) $this->zone->getKey(), 'name' => 'Labeled'];
    }
}
