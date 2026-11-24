<?php

namespace Tests\Feature\Orchid;

use App\Http\Controllers\Orchid\PhotoController;
use App\Infrastructure\Models\Photo;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PlantPhotoApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Zone $zone;

    private Plant $plant;

    protected function setUp(): void
    {
        parent::setUp();
        Route::post('/test/orchid/plants/{plantId}/photos', [PhotoController::class, 'store'])->middleware('auth:sanctum');
        Storage::fake('local');
        $this->owner = UserFactory::new()->create();
        $this->zone = $this->zoneFor($this->owner);
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->id,
            'zone_id' => $this->zone->id,
            'name' => '蘭',
            'category' => 'unidentified',
        ]);
        $this->actingAs($this->owner);
    }

    private function zoneFor(User $owner): Zone
    {
        $site = Site::query()->create(['user_id' => $owner->id, 'name' => '拠点']);

        return Zone::query()->create([
            'user_id' => $owner->id,
            'site_id' => $site->id,
            'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
    }

    private function endpoint(?int $plantId = null): string
    {
        return '/test/orchid/plants/'.($plantId ?? $this->plant->id).'/photos';
    }

    public function test_photo_stores_supported_subjects_and_date_for_the_owned_plant(): void
    {
        foreach (['whole_plant', 'roots_and_pot', 'new_shoot', 'label'] as $subject) {
            $path = $this->postJson($this->endpoint(), $this->payload(['subject' => $subject]))
                ->assertCreated()->assertJsonPath('imageable_type', 'plant')->json('path');
            Storage::disk('local')->assertExists($path);
            $this->assertDatabaseHas('photos', [
                'user_id' => $this->owner->id,
                'imageable_type' => 'plant',
                'imageable_id' => $this->plant->id,
                'subject' => $subject,
                'taken_at' => '2026-11-23 00:00:00',
                'path' => $path,
            ]);
        }
    }

    public function test_photo_rejects_invalid_subjects_dates_formats_and_sizes(): void
    {
        $png = UploadedFile::fake()->image('orchid.png');
        $wrongExtension = new UploadedFile($png->getPathname(), 'orchid.txt', null, null, true);
        $cases = [
            ['subject', 'flower'],
            ['taken_at', now()->addDay()->toDateString()],
            ['image', $wrongExtension],
            ['image', UploadedFile::fake()->image('orchid.gif')],
            ['image', UploadedFile::fake()->image('orchid.png')->size(10241)],
        ];
        foreach ($cases as [$field, $value]) {
            $this->postJson($this->endpoint(), $this->payload([$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseEmpty('photos');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_photo_rejects_missing_foreign_and_non_plant_targets(): void
    {
        $this->postJson($this->endpoint(999999), $this->payload())->assertNotFound();
        $this->postJson($this->endpoint(), $this->payload(['imageable_type' => 'zone']))
            ->assertUnprocessable()->assertJsonValidationErrors('imageable_type');
        $this->actingAs(UserFactory::new()->create())->postJson($this->endpoint(), $this->payload())->assertNotFound();

        $this->assertDatabaseEmpty('photos');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_photo_removes_the_uploaded_file_when_photo_persistence_fails(): void
    {
        Photo::created(static fn () => throw new \RuntimeException('Simulated photo persistence failure'));

        $this->postJson($this->endpoint(), $this->payload())->assertInternalServerError();

        $this->assertDatabaseEmpty('photos');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'imageable_type' => 'plant',
            'subject' => 'whole_plant',
            'taken_at' => '2026-11-23',
            'image' => UploadedFile::fake()->image('orchid.png'),
        ];
    }
}
