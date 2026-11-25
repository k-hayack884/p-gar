<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Photo;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertEquals($visible, OrchidPhotoAnalysis::query()->whereKey($existing)->firstOrFail()->getAttribute('findings'));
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

    public function test_latest_success_applies_corrections_and_exposes_the_last_failure(): void
    {
        $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('effective_findings', null)
            ->assertJsonPath('last_attempt_failed', false);
        $this->postJson($endpoint)->assertCreated();
        $analysis = OrchidPhotoAnalysis::query()->create([
            'photo_id' => $photo['id'], 'findings' => $this->findings(),
            'correction' => ['leaves' => null, 'new_roots' => '新根'],
            'original_response' => 'raw',
        ]);
        OrchidPhotoAnalysis::query()->create(['photo_id' => $photo['id'], 'failure_reason' => 'provider_error']);

        $this->getJson($endpoint)->assertOk()
            ->assertJsonPath('findings.leaves', '緑色の葉')
            ->assertJsonPath('correction.new_roots', '新根')
            ->assertJsonPath('effective_findings.new_roots', '新根')
            ->assertJsonPath('effective_findings.leaves', null)
            ->assertJsonPath('effective_findings.label_candidates', ['蘭'])
            ->assertJsonPath('analyzed_at', $analysis->getAttribute('created_at')->toJSON())
            ->assertJsonPath('last_attempt_failed', true)
            ->assertJsonPath('failure_reason', 'provider_error')
            ->assertJsonMissingPath('original_response');
        $this->getJson($this->endpoint($this->plantFor($this->owner), $photo['id']))->assertNotFound();
        $this->plant->update(['category' => 'tomato']);
        $this->getJson($endpoint)->assertNotFound();
    }

    #[DataProvider('analysisOperations')]
    public function test_foreign_plant_is_rejected_even_if_the_photo_belongs_to_the_caller(string $method): void
    {
        $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $id = $this->postJson($endpoint)->assertCreated()->json('id');
        $this->plant->update(['user_id' => UserFactory::new()->create()->getKey()]);

        $this->json($method, $method === 'PATCH' ? "$endpoint/$id" : $endpoint, [
            'label_candidates' => [], 'new_roots' => '新根', 'leaves' => null, 'potting_medium' => null,
        ])->assertNotFound();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $id, 'correction' => null]);
    }

    public static function analysisOperations(): array
    {
        return [['GET'], ['POST'], ['PATCH']];
    }

    public function test_transfer_failure_is_recorded_without_disclosing_provider_details(): void
    {
        config(['app.debug' => true]);
        $log = Log::spy();
        Http::fake(function (Request $request) {
            throw new RequestException('cURL error 56: receive failure for '.$request->url(), $request->toPsrRequest());
        });
        $photo = $this->upload($this->plant);

        $id = $this->postJson($this->endpoint($this->plant, $photo['id']))
            ->assertStatus(502)->assertJsonPath('failure_reason', 'connection_error')
            ->assertDontSee('fixture-model')->assertDontSee('generativelanguage.googleapis.com')
            ->assertDontSee($this->credential)->json('id');

        $this->assertDatabaseCount('orchid_photo_analyses', 1);
        $this->assertDatabaseHas('orchid_photo_analyses', [
            'id' => $id, 'photo_id' => $photo['id'], 'failure_reason' => 'connection_error',
            'findings' => null, 'original_response' => null,
        ]);
        $log->shouldNotHaveReceived('error');
        $log->shouldNotHaveReceived('warning');
        $log->shouldNotHaveReceived('log');
    }

    public function test_photo_must_belong_to_the_user_and_be_attached_to_an_orchid_plant(): void
    {
        $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        $image = Photo::query()->findOrFail($photo['id']);
        $endpoint = $this->endpoint($this->plant, $photo['id']);

        $this->plant->update(['category' => 'tomato']);
        $this->postJson($endpoint)->assertNotFound();
        $this->plant->update(['category' => 'unidentified']);

        $image->update(['user_id' => UserFactory::new()->createOne()->getKey()]);
        $this->postJson($endpoint)->assertNotFound();
        $image->update(['user_id' => $this->owner->getKey(), 'imageable_type' => 'zone']);
        $this->postJson($endpoint)->assertNotFound();

        Http::assertNothingSent();
        $this->assertDatabaseEmpty('orchid_photo_analyses');
    }

    public function test_failed_analysis_cannot_be_corrected(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $photo = $this->upload($this->plant);
        $endpoint = $this->endpoint($this->plant, $photo['id']);
        $id = $this->postJson($endpoint)->assertStatus(502)->json('id');

        $this->patchJson("$endpoint/$id", [
            'label_candidates' => [], 'new_roots' => '新根', 'leaves' => null, 'potting_medium' => null,
        ])->assertNotFound();
        $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $id, 'correction' => null]);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidFindings')]
    public function test_invalid_findings_are_recorded_as_failure(array $overrides): void
    {
        $this->fakeFindings([...$this->findings(), ...$overrides]);
        $photo = $this->upload($this->plant);

        $id = $this->postJson($this->endpoint($this->plant, $photo['id']))
            ->assertStatus(502)->assertJsonPath('failure_reason', 'invalid_response')->json('id');

        $this->assertDatabaseHas('orchid_photo_analyses', [
            'id' => $id, 'failure_reason' => 'invalid_response', 'findings' => null, 'original_response' => null,
        ]);
    }

    public static function invalidFindings(): array
    {
        return [
            'visible with question' => [['pot_center_moisture_visible' => true]],
            'hidden without question' => [['pot_center_moisture_question' => null]],
            'unexpected category' => [['category' => 'unidentified']],
            'too many candidates' => [['label_candidates' => array_fill(0, 21, '蘭')]],
        ];
    }

    public function test_non_image_is_rejected_without_sending_a_request(): void
    {
        $this->fakeFindings($this->findings());
        $photo = $this->upload($this->plant);
        Storage::disk('local')->put($photo['path'], 'plain text');

        $id = $this->postJson($this->endpoint($this->plant, $photo['id']))
            ->assertUnprocessable()->assertJsonPath('failure_reason', 'image_unavailable')->json('id');

        Http::assertNothingSent();
        $this->assertDatabaseHas('orchid_photo_analyses', ['id' => $id, 'failure_reason' => 'image_unavailable']);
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
        Http::fake(function (Request $request, array $options) use ($original) {
            $this->assertSame(30, $options['timeout']);
            $this->assertSame(5, $options['connect_timeout']);
            $this->assertFalse($options['allow_redirects']);

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $original]]]]],
            ]);
        });

        return $original;
    }
}
