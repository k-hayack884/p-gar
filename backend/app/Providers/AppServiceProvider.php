<?php

namespace App\Providers;

use App\Application\Services\Orchid\PhotoAnalysisClient;
use App\Application\Services\Push\PushSender;
use App\Domain\Repositories\Auth\AuthRepositoryInterface;
use App\Domain\Repositories\PlantRepositoryInterface;
use App\Domain\Repositories\SiteRepositoryInterface;
use App\Domain\Repositories\WorkLogRepositoryInterface;
use App\Domain\Repositories\ZoneRepositoryInterface;
use App\Infrastructure\Clients\GeminiPhotoClient;
use App\Infrastructure\Clients\OrchidAlertAiServiceProvider;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use App\Infrastructure\Push\PushHttpClientFactory;
use App\Infrastructure\Push\WebPushSender;
use App\Infrastructure\Repositories\Auth\EloquentAuthRepository;
use App\Infrastructure\Repositories\PlantEloquentRepository;
use App\Infrastructure\Repositories\SiteEloquentRepository;
use App\Infrastructure\Repositories\WorkLogEloquentRepository;
use App\Infrastructure\Repositories\ZoneEloquentRepository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AuthRepositoryInterface::class, EloquentAuthRepository::class);
        $this->app->bind(SiteRepositoryInterface::class, SiteEloquentRepository::class);
        $this->app->bind(ZoneRepositoryInterface::class, ZoneEloquentRepository::class);
        $this->app->bind(PlantRepositoryInterface::class, PlantEloquentRepository::class);
        $this->app->bind(WorkLogRepositoryInterface::class, WorkLogEloquentRepository::class);
        $this->app->bind(PhotoAnalysisClient::class, GeminiPhotoClient::class);
        $this->app->register(OrchidAlertAiServiceProvider::class);
        $this->app->singleton(WebPushSender::class, fn (): WebPushSender => new WebPushSender(
            PushHttpClientFactory::make(),
            config('services.web_push.public_key'),
            config('services.web_push.private_key'),
            config('services.web_push.subject'),
        ));
        $this->app->bind(PushSender::class, WebPushSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'site' => Site::class,
            'zone' => Zone::class,
            'plant' => Plant::class,
            'work_log' => WorkLog::class,
        ]);
    }
}
