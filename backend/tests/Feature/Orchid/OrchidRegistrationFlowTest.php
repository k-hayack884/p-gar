<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrchidRegistrationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/orchid';

    public function test_every_orchid_route_requires_authentication(): void
    {
        $this->postJson(self::API.'/zones')->assertUnauthorized();
        $this->postJson(self::API.'/plants')->assertUnauthorized();
        $this->getJson(self::API.'/plants?q=orchid')->assertUnauthorized();
        $this->patchJson(self::API.'/plants/1/identity')->assertUnauthorized();
        $this->postJson(self::API.'/plants/1/moves')->assertUnauthorized();
        $this->postJson(self::API.'/plants/1/observations')->assertUnauthorized();
        $this->postJson(self::API.'/plants/1/photos')->assertUnauthorized();
    }

    public function test_registration_through_identification_preserves_the_plant_and_its_history(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 00:00:00', 'UTC'));
        $disk = Storage::fake('local');
        $owner = UserFactory::new()->createOne();
        $this->login($owner);
        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '自宅']);
        $zone = $this->createZone($site, '窓辺');
        $destination = $this->createZone($site, '棚');

        $plant = $this->postJson(self::API.'/plants', ['zone_id' => $zone, 'name' => '購入時の蘭'])
            ->assertCreated()->assertJsonPath('category', 'unidentified')->json('id');
        $url = self::API.'/plants/'.$plant;
        $move = ['zone_id' => $destination, 'moved_at' => '2026-11-23 10:00:00'];
        $observation = ['observed_at' => '2026-11-23 10:15:00', 'new_growth' => '新根'];
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00', 'Asia/Tokyo'));
        $this->postJson($url.'/moves', $move)->assertCreated();
        $this->postJson($url.'/observations', $observation)->assertCreated();
        $path = $this->post($url.'/photos', $this->photo(), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('imageable_type', 'plant')->json('path');

        $this->patchJson($url.'/identity', ['category' => 'dendrobium_nobile', 'scientific_name' => 'Dendrobium nobile'])
            ->assertOk()->assertJsonPath('id', $plant)->assertJsonPath('category', 'dendrobium_nobile');
        $this->getJson(self::API.'/plants?q=Dendrobium%20nobile')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $plant);

        $this->assertDatabaseCount('plants', 1);
        $this->assertDatabaseHas('plants', ['id' => $plant, 'user_id' => $owner->getKey(), 'zone_id' => $destination]);
        $this->assertDatabaseHas('moves', ['plant_id' => $plant] + $move);
        $this->assertDatabaseHas('observations', ['plant_id' => $plant] + $observation);
        $this->assertDatabaseHas('photos', [
            'user_id' => $owner->getKey(), 'imageable_type' => 'plant', 'imageable_id' => $plant, 'path' => $path,
        ]);
        $this->assertTrue($disk->exists($path));

        $this->postJson('/api/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->getJson(self::API.'/plants?q=Dendrobium')->assertUnauthorized();
    }

    public function test_photo_date_uses_today_in_japan(): void
    {
        Storage::fake('local');
        $owner = UserFactory::new()->createOne();
        $this->actingAs($owner);
        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '自宅']);
        $zone = $this->createZone($site, '窓辺');
        $plant = $this->postJson(self::API.'/plants', ['zone_id' => $zone, 'name' => '蘭'])
            ->assertCreated()->json('id');
        $url = self::API.'/plants/'.$plant.'/photos';

        $this->travelTo(Carbon::parse('2026-11-25 00:30', 'Asia/Tokyo'), function () use ($url): void {
            $this->post($url, ['taken_at' => '2026-11-25'] + $this->photo(), ['Accept' => 'application/json'])
                ->assertCreated();
            $this->post($url, ['taken_at' => '2026-11-26'] + $this->photo(), ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('taken_at');
        });

        $this->assertDatabaseCount('photos', 1);
    }

    public function test_another_owner_cannot_use_the_site_zone_or_plant(): void
    {
        Storage::fake('local');
        $owner = UserFactory::new()->createOne();
        $other = UserFactory::new()->createOne();
        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '自宅']);
        $this->actingAs($owner);
        $zone = $this->createZone($site, '窓辺');
        $plant = $this->postJson(self::API.'/plants', ['zone_id' => $zone, 'name' => '固有名の蘭'])
            ->assertCreated()->json('id');
        $url = self::API.'/plants/'.$plant;

        $this->actingAs($other);
        $this->postJson(self::API.'/zones', ['site_id' => $site->getKey(), 'name' => '棚'])->assertNotFound();
        $this->postJson(self::API.'/plants', ['zone_id' => $zone, 'name' => '蘭'])->assertNotFound();
        $this->patchJson($url.'/identity', ['category' => 'vanda'])->assertNotFound();
        $this->getJson(self::API.'/plants?q='.rawurlencode('固有名の蘭'))->assertOk()->assertExactJson([]);
        $this->postJson($url.'/moves', ['zone_id' => $zone, 'moved_at' => '2026-11-23 10:00:00'])->assertNotFound();
        $this->postJson($url.'/observations', ['observed_at' => '2026-11-23 10:10:00', 'new_growth' => '新根'])->assertNotFound();
        $this->post($url.'/photos', $this->photo(), ['Accept' => 'application/json'])->assertNotFound();

        $otherSite = Site::query()->create(['user_id' => $other->getKey(), 'name' => '別の自宅']);
        $otherZone = $this->createZone($otherSite, '棚');
        $otherPlant = $this->postJson(self::API.'/plants', ['zone_id' => $otherZone, 'name' => '別の蘭'])
            ->assertCreated()->json('id');
        $this->postJson(self::API.'/plants/'.$otherPlant.'/moves', [
            'zone_id' => $zone, 'moved_at' => '2026-11-23 10:00:00',
        ])->assertNotFound();

        $this->assertDatabaseEmpty('moves');
        $this->assertDatabaseEmpty('observations');
        $this->assertDatabaseEmpty('photos');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_non_orchid_zone_is_rejected_for_registration_and_move(): void
    {
        $owner = UserFactory::new()->createOne();
        $this->actingAs($owner);
        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '自宅']);
        $orchidZone = $this->createZone($site, '窓辺');
        $gardenZone = Zone::query()->create([
            'user_id' => $owner->getKey(),
            'site_id' => $site->getKey(),
            'name' => '家庭菜園',
            'cultivation_type' => 'vegetable',
        ])->getKey();
        $plantId = $this->postJson(self::API.'/plants', ['zone_id' => $orchidZone, 'name' => '蘭'])
            ->assertCreated()->json('id');

        $this->postJson(self::API.'/plants', ['zone_id' => $gardenZone, 'name' => '別の蘭'])
            ->assertNotFound();
        $this->postJson(self::API.'/plants/'.$plantId.'/moves', [
            'zone_id' => $gardenZone,
            'moved_at' => '2026-11-23 10:00:00',
        ])->assertNotFound();

        $this->assertDatabaseCount('plants', 1);
        $this->assertDatabaseHas('plants', ['id' => $plantId, 'zone_id' => $orchidZone]);
        $this->assertDatabaseEmpty('moves');
    }

    public function test_garden_plant_cannot_be_used_by_orchid_endpoints(): void
    {
        Storage::fake('local');
        $owner = UserFactory::new()->createOne();
        $this->actingAs($owner);
        $site = Site::query()->create(['user_id' => $owner->getKey(), 'name' => '自宅']);
        $zone = $this->createZone($site, '窓辺');
        $plant = Plant::query()->create([
            'user_id' => $owner->getKey(), 'zone_id' => $zone, 'name' => 'トマト', 'category' => 'tomato',
        ]);
        $url = self::API.'/plants/'.$plant->getKey();

        $this->postJson($url.'/moves', ['zone_id' => $zone, 'moved_at' => '2026-11-23 10:00:00'])
            ->assertNotFound();
        $this->postJson($url.'/observations', ['observed_at' => '2026-11-23 10:15:00', 'new_growth' => '新芽'])
            ->assertNotFound();
        $this->post($url.'/photos', $this->photo(), ['Accept' => 'application/json'])
            ->assertNotFound();
        $this->patchJson($url.'/identity', ['category' => 'vanda'])->assertNotFound();

        $this->assertDatabaseHas('plants', ['id' => $plant->getKey(), 'category' => 'tomato']);
        $this->assertDatabaseEmpty('moves');
        $this->assertDatabaseEmpty('observations');
        $this->assertDatabaseEmpty('photos');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function login(User $owner): void
    {
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173'])
            ->postJson('/api/auth/login', ['email' => $owner->getAttribute('email'), 'password' => 'password'])
            ->assertOk()->assertJsonPath('id', $owner->getKey());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('id', $owner->getKey());
    }

    private function createZone(Site $site, string $name): int
    {
        return $this->postJson(self::API.'/zones', ['site_id' => $site->getKey(), 'name' => $name])
            ->assertCreated()->json('id');
    }

    private function photo(): array
    {
        return [
            'imageable_type' => 'plant',
            'subject' => 'whole_plant',
            'taken_at' => '2026-11-23',
            'image' => UploadedFile::fake()->image('orchid.png'),
        ];
    }
}
