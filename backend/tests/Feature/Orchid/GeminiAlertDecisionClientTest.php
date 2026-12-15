<?php

namespace Tests\Feature\Orchid;

use App\Application\Services\Orchid\AlertDecisionClient;
use App\Infrastructure\Clients\GeminiAlertDecisionClient;
use App\Infrastructure\Clients\OrchidAlertAiServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class GeminiAlertDecisionClientTest extends TestCase
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test-version:generateContent';

    private const CANDIDATE = ['kind' => 'cold', 'evidence_refs' => ['forecast-1']];

    private const RESULT = [
        'decision' => 'notify',
        'urgency' => 'high',
        'reason_codes' => ['forecast_supports_action'],
        'evidence_refs' => ['forecast-1'],
    ];

    public function test_resolves_the_client_and_sends_the_candidate_with_a_response_schema(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response(self::envelope(json_encode(self::RESULT, JSON_THROW_ON_ERROR)))]);
        $client = $this->client();

        self::assertInstanceOf(GeminiAlertDecisionClient::class, $client);
        self::assertSame(self::RESULT + [
            'model_version' => 'gemini-test-version',
            'prompt_version' => 'prompt-test-version',
        ], $client->decide(self::CANDIDATE));

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();
            $schema = $data['generationConfig']['responseJsonSchema'];
            self::assertSame('POST', $request->method());
            self::assertSame(self::URL, $request->url());
            self::assertTrue($request->hasHeader('x-goog-api-key', 'test-key'));
            self::assertSame(self::CANDIDATE, json_decode($data['contents'][0]['parts'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
            self::assertNotEmpty($data['systemInstruction']['parts'][0]['text']);
            self::assertSame('application/json', $data['generationConfig']['responseMimeType']);
            self::assertSame(array_keys(self::RESULT), $schema['required']);
            self::assertFalse($schema['additionalProperties']);

            return true;
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('environmentConfigurations')]
    public function test_resolves_alert_configuration_from_environment(array $environment, ?string $key, ?string $model, string $prompt): void
    {
        $environment += array_fill_keys([
            'ORCHID_ALERT_GEMINI_API_KEY',
            'ORCHID_ALERT_GEMINI_MODEL',
            'ORCHID_ALERT_GEMINI_PROMPT_VERSION',
            'ORCHID_PHOTO_GEMINI_API_KEY',
            'ORCHID_PHOTO_GEMINI_MODEL',
        ], '');
        $originalServer = array_intersect_key($_SERVER, $environment);
        try {
            $_SERVER = $environment + $_SERVER;
            config(['orchid_alert_gemini' => require config_path('orchid_alert_gemini.php')]);
        } finally {
            $_SERVER = $originalServer + array_diff_key($_SERVER, $environment);
        }

        Log::spy();
        Http::preventStrayRequests();
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
        Http::fake([$url => Http::response(self::envelope(json_encode(self::RESULT, JSON_THROW_ON_ERROR)))]);
        $this->app->forgetInstance(GeminiAlertDecisionClient::class);
        $client = $this->app->make(GeminiAlertDecisionClient::class);
        (new OrchidAlertAiServiceProvider($this->app))->boot($client);

        $actual = $client->decide(self::CANDIDATE);
        if ($key === null) {
            $this->assertHold($actual, 'not_configured');
            self::assertNull($actual['model_version']);
            self::assertSame($prompt, $actual['prompt_version']);
            Http::assertNothingSent();
            Log::shouldHaveReceived('warning')->once()->with('Orchid alert Gemini configuration is incomplete or invalid.');

            return;
        }

        self::assertSame(self::RESULT + ['model_version' => $model, 'prompt_version' => $prompt], $actual);
        Http::assertSent(static fn (Request $request): bool => $request->url() === $url && $request->hasHeader('x-goog-api-key', $key));
        Http::assertSentCount(1);
        Log::shouldNotHaveReceived('warning');
    }

    public static function environmentConfigurations(): iterable
    {
        $alert = [
            'ORCHID_ALERT_GEMINI_API_KEY' => 'test-alert-key',
            'ORCHID_ALERT_GEMINI_MODEL' => 'gemini-alert-test',
            'ORCHID_ALERT_GEMINI_PROMPT_VERSION' => 'alert-custom-test',
        ];
        $photo = [
            'ORCHID_PHOTO_GEMINI_API_KEY' => 'test-photo-key',
            'ORCHID_PHOTO_GEMINI_MODEL' => 'gemini-3.8-flash',
        ];
        yield 'alert only' => [$alert, 'test-alert-key', 'gemini-alert-test', 'alert-custom-test'];
        yield 'photo only' => [$photo, 'test-photo-key', 'gemini-3.8-flash', 'alert-v1'];
        yield 'both configured' => [$alert + $photo, 'test-alert-key', 'gemini-alert-test', 'alert-custom-test'];
        yield 'both empty' => [[], null, null, 'alert-v1'];
        yield 'alert key only with photo model' => [
            ['ORCHID_ALERT_GEMINI_API_KEY' => 'test-alert-key'] + $photo,
            'test-alert-key',
            'gemini-3.8-flash',
            'alert-v1',
        ];
    }

    public function test_decline_high_notify_low_and_model_hold_are_preserved(): void
    {
        $client = $this->client();
        $sequence = Http::fakeSequence(self::URL);
        $cases = [
            ['decision' => 'decline', 'urgency' => 'high'],
            ['decision' => 'notify', 'urgency' => 'low'],
            ['decision' => 'hold', 'urgency' => 'medium', 'evidence_refs' => []],
        ];
        foreach ($cases as $overrides) {
            $sequence->push(self::envelope(json_encode($overrides + self::RESULT, JSON_THROW_ON_ERROR)));
        }
        foreach ($cases as $overrides) {
            $result = $overrides + self::RESULT;
            $actual = $client->decide(self::CANDIDATE);
            self::assertSame($result['decision'], $actual['decision']);
            self::assertSame($result['urgency'], $actual['urgency']);
            self::assertSame($result['evidence_refs'], $actual['evidence_refs']);
        }
    }

    #[DataProvider('invalidResponses')]
    public function test_holds_on_invalid_or_insufficient_responses(string $text, string $finishReason, string $reason): void
    {
        Http::fake([self::URL => Http::response(self::envelope($text, $finishReason))]);

        $this->assertHold($this->client()->decide(self::CANDIDATE), $reason);
    }

    public static function invalidResponses(): iterable
    {
        $encode = static fn (array $data): string => json_encode($data, JSON_THROW_ON_ERROR);

        yield 'fabricated evidence' => [$encode(['evidence_refs' => ['forecast-1', 'invented-2']] + self::RESULT), 'STOP', 'invalid_evidence_ref'];
        yield 'malformed JSON' => ['{"decision":', 'STOP', 'invalid_response'];
        yield 'extra field' => [$encode(self::RESULT + ['model_version' => 'fabricated']), 'STOP', 'invalid_response'];
        yield 'missing field' => [$encode(array_diff_key(self::RESULT, ['reason_codes' => null])), 'STOP', 'invalid_response'];
        yield 'unknown decision' => [$encode(['decision' => 'send'] + self::RESULT), 'STOP', 'invalid_response'];
        yield 'unknown urgency' => [$encode(['urgency' => 'danger'] + self::RESULT), 'STOP', 'invalid_response'];
        yield 'object in place of array' => [$encode(['reason_codes' => (object) ['0' => 'reason']] + self::RESULT), 'STOP', 'invalid_response'];
        yield 'numeric evidence' => [$encode(['evidence_refs' => [1]] + self::RESULT), 'STOP', 'invalid_response'];
        yield 'empty reasons' => [$encode(['reason_codes' => []] + self::RESULT), 'STOP', 'invalid_response'];
        yield 'empty evidence' => [$encode(['evidence_refs' => []] + self::RESULT), 'STOP', 'insufficient_evidence'];
        yield 'incomplete generation' => [$encode(self::RESULT), 'MAX_TOKENS', 'invalid_response'];
    }

    public function test_holds_without_contacting_gemini_when_input_has_no_evidence(): void
    {
        Http::fake();

        $this->assertHold($this->client()->decide(['evidence_refs' => []]), 'insufficient_evidence');
        Http::assertNothingSent();
    }

    public function test_holds_on_timeout_without_logging_exception_details(): void
    {
        Log::spy();
        Http::fake([self::URL => Http::failedConnection('cURL error 28: timeout with private details')]);

        $this->assertHold($this->client()->decide(self::CANDIDATE), 'connection_error');
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_holds_on_http_500_without_accepting_the_response_body(): void
    {
        Http::fake([self::URL => Http::response(self::envelope(json_encode(self::RESULT, JSON_THROW_ON_ERROR)), 500)]);

        $this->assertHold($this->client()->decide(self::CANDIDATE), 'provider_error');
    }

    public function test_holds_on_malformed_provider_envelope(): void
    {
        Http::fake([self::URL => Http::response('<html>')]);

        $this->assertHold($this->client()->decide(self::CANDIDATE), 'invalid_response');
    }

    public function test_holds_when_candidate_encoding_fails(): void
    {
        Http::fake();

        $this->assertHold($this->client()->decide(self::CANDIDATE + ['value' => INF]), 'request_error');
        Http::assertNothingSent();
    }

    public function test_missing_configuration_warns_on_boot_once_and_never_calls_gemini(): void
    {
        Log::spy();
        Http::fake();
        $client = $this->client(['prompt_version' => null]);
        $provider = new OrchidAlertAiServiceProvider($this->app);
        $provider->boot($client);

        $actual = $client->decide(self::CANDIDATE);
        $this->assertHold($actual, 'not_configured');
        self::assertNull($actual['prompt_version']);
        $this->assertHold($client->decide(self::CANDIDATE), 'not_configured');
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->with('Orchid alert Gemini configuration is incomplete or invalid.');
    }

    public function test_other_missing_or_invalid_configuration_also_prevents_requests(): void
    {
        Http::fake();
        foreach ([['key' => null], ['model' => null], ['model' => '../wrong']] as $overrides) {
            $this->assertHold($this->client($overrides)->decide(self::CANDIDATE), 'not_configured');
        }
        Http::assertNothingSent();
    }

    private function client(array $overrides = []): AlertDecisionClient
    {
        config(['orchid_alert_gemini' => $overrides + [
            'key' => 'test-key',
            'model' => 'gemini-test-version',
            'prompt_version' => 'prompt-test-version',
        ]]);
        $this->app->forgetInstance(GeminiAlertDecisionClient::class);

        return $this->app->make(AlertDecisionClient::class);
    }

    private static function envelope(string $text, string $finishReason = 'STOP'): array
    {
        return ['candidates' => [[
            'finishReason' => $finishReason,
            'content' => ['parts' => [['text' => $text]]],
        ]]];
    }

    private function assertHold(array $actual, string $reason): void
    {
        self::assertSame('hold', $actual['decision']);
        self::assertNull($actual['urgency']);
        self::assertSame([$reason], $actual['reason_codes']);
        self::assertSame([], $actual['evidence_refs']);
    }
}
