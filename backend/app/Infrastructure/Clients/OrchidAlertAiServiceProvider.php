<?php

namespace App\Infrastructure\Clients;

use App\Application\Services\Orchid\AlertDecisionClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

final class OrchidAlertAiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GeminiAlertDecisionClient::class, static fn () => new GeminiAlertDecisionClient(
            config('orchid_alert_gemini.key'),
            config('orchid_alert_gemini.model'),
            config('orchid_alert_gemini.prompt_version'),
        ));
        $this->app->alias(GeminiAlertDecisionClient::class, AlertDecisionClient::class);
    }

    public function boot(GeminiAlertDecisionClient $client): void
    {
        if (! $client->isConfigured()) {
            Log::warning('Orchid alert Gemini configuration is incomplete or invalid.');
        }
    }
}
