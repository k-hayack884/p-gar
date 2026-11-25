<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhotoAnalysisApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Plant $plant;

    private string $credential;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        $this->credential = bin2hex(random_bytes(24));
        config([
            'services.orchid_photo_gemini.key' => $this->credential,
            'services.orchid_photo_gemini.model' => 'fixture-model',
        ]);
        $this->owner = UserFactory::new()->create();
        $this->plant = $this->plantFor($this->owner);
        $this->actingAs($this->owner);
    }

    public function test_only_explicit_analysis_sends_the_selected_image_and_saves_the_question(): void
    {
        $original = $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $selected = $this->upload($this->plant, 20);
        $this->assertNotSame($photo['id'], $selected['id']);
        Http::assertNothingSent();
        $this->assertDatabaseEmpty('orchid_photo_analyses');

        $analysis = $this->postJson($this->endpoint($this->plant, $selected['id']))
            ->assertCreated()
            ->assertJson(['findings' => $this->findings()])
            ->assertJsonMissingPath('original_response')
            ->json('id');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/fixture-model:generateContent'
            && $request->hasHeader('x-goog-api-key', $this->credential)
            && ! str_contains($request->body(), $this->credential)
            && $request['contents'][0]['parts'][1]['inlineData'] === [
                'mimeType' => 'image/png',
                'data' => base64_encode((string) Storage::disk('local')->get($selected['path'])),
            ]);
        $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $analysis, 'photo_id' => $selected['id'], 'original_response' => $original]);
        $this->assertSame('unidentified', $this->plant->refresh()->category);
    }

    public function test_unconfigured_analysis_records_failure_without_sending_a_request(): void
    {
        Http::fake();
        $photo = $this->upload($this->plant);
        foreach (['key', 'model'] as $setting) {
            $previous = config("services.orchid_photo_gemini.{$setting}");
            config(["services.orchid_photo_gemini.{$setting}" => '']);
            $this->postJson($this->endpoint($this->plant, $photo['id']))
                ->assertServiceUnavailable()->assertJsonPath('failure_reason', 'not_configured');
            config(["services.orchid_photo_gemini.{$setting}" => $previous]);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('orchid_photo_analyses', 2);
        $this->assertDatabaseHas('orchid_photo_analyses', ['photo_id' => $photo['id'], 'findings' => null, 'original_response' => null]);
        $this->assertDatabaseHas('photos', ['id' => $photo['id']]);
        Storage::disk('local')->assertExists($photo['path']);
    }

    public function test_provider_errors_timeout_and_invalid_results_preserve_existing_records(): void
    {
        $visible = [...$this->findings(), 'pot_center_moisture_visible' => true, 'pot_center_moisture_question' => null];
        $original = $this->fakeFindings($visible);
        $photo = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $observation = $this->postJson("/api/orchid/plants/{$this->plant->id}/observations", [
            'observed_at' => '2026-11-23 09:00:00',
            'new_growth' => '新根',
        ]);
        $observation->assertCreated();
        $existing = $this->postJson($endpoint)->assertCreated()->assertJson(['findings' => $visible])->json('id');

        Log::spy();
        foreach ([
            'provider_error' => Http::response(['error' => $this->credential], 503),
            'connection_error' => Http::failedConnection('Timed out'),
            'invalid_response' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"label_candidates":42}']]]]]]),
        ] as $reason => $response) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $attempts = 0;
            Http::fake(function () use ($response, &$attempts) {
                $attempts++;

                return $response;
            });
            $id = $this->postJson($endpoint)->assertStatus(502)->assertJsonPath('failure_reason', $reason)
                ->assertDontSee($this->credential)->json('id');
            $this->assertSame(1, $attempts);
            $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $id, 'findings' => null, 'original_response' => null]);
        }
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $existing, 'original_response' => $original, 'failure_reason' => null]);
        $this->assertDatabaseCount('photos', 1);
        $this->assertDatabaseCount('observations', 1);
        Storage::disk('local')->assertExists($photo['path']);
    }

    public function test_correction_keeps_the_original_and_accepts_only_valid_findings(): void
    {
        $original = $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $id = $this->postJson($endpoint)->assertCreated()->json('id');

        $this->patchJson("$endpoint/$id", ['label_candidates' => ['wrong' => '蘭']])
            ->assertUnprocessable()->assertJsonValidationErrors(['label_candidates', 'new_roots']);
        $correction = ['label_candidates' => [], 'new_roots' => '新根を確認', 'leaves' => null, 'potting_medium' => 'バーク'];
        $this->patchJson("$endpoint/$id", [...$correction, 'findings' => null])
            ->assertOk()->assertJson(['correction' => $correction])->assertJson(['findings' => $this->findings()]);

        $analysis = OrchidPhotoAnalysis::query()->findOrFail($id);
        $this->assertSame($original, $analysis->original_response);
        $this->assertEquals($correction, $analysis->correction);
        Http::assertSentCount(1);
    }

    public function test_access_requires_ownership_and_matching_plant_photo_and_analysis(): void
    {
        $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $anotherPlant = $this->plantFor($this->owner);
        $otherPhoto = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $id = $this->postJson($endpoint)->assertCreated()->json('id');
        $correction = ['label_candidates' => [], 'new_roots' => null, 'leaves' => null, 'potting_medium' => null];

        $this->postJson($this->endpoint($anotherPlant, $photo['id']))->assertNotFound();
        $this->postJson($this->endpoint($this->plant, 999999))->assertNotFound();
        $this->patchJson($this->endpoint($this->plant, $otherPhoto['id'])."/$id", $correction)->assertNotFound();
        $other = UserFactory::new()->create();
        $this->actingAs($other);
        $otherPlant = $this->plantFor($other);
        $this->postJson($this->endpoint($otherPlant, $photo['id']))->assertNotFound();
        $this->postJson($endpoint)->assertNotFound();
        $this->patchJson("$endpoint/$id", $correction)->assertNotFound();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('orchid_photo_analyses', 1);
    }

    private function plantFor(User $user): Plant
    {
        $site = Site::query()->create(['user_id' => $user->id, 'name' => '拠点']);
        $zone = Zone::query()->create([
            'user_id' => $user->id, 'site_id' => $site->id, 'name' => '窓辺',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);

        return Plant::query()->create([
            'user_id' => $user->id, 'zone_id' => $zone->id, 'name' => '蘭', 'category' => 'unidentified',
        ]);
    }

    /** @return array{id: int, path: string} */
    private function upload(Plant $plant, int $width = 10): array
    {
        return $this->postJson("/api/orchid/plants/{$plant->id}/photos", [
            'imageable_type' => 'plant', 'subject' => 'label', 'taken_at' => '2026-11-23',
            'image' => UploadedFile::fake()->image('orchid.png', $width),
        ])->assertCreated()->json();
    }

    private function endpoint(Plant $plant, int $photoId): string
    {
        return "/api/orchid/plants/{$plant->id}/photos/{$photoId}/analyses";
    }

    private function findings(): array
    {
        return [
            'label_candidates' => ['蘭'], 'new_roots' => null, 'leaves' => '緑色の葉', 'potting_medium' => null,
            'pot_center_moisture_visible' => false, 'pot_center_moisture_question' => '鉢の中心は湿っていますか？',
        ];
    }

    private function fakeFindings(array $findings): string
    {
        $original = json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $original]]]]],
        ])]);

        return $original;
    }
}
