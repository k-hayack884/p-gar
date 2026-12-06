<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Orchid\FertilizingController;
use App\Http\Controllers\Orchid\MoistureCheckController;
use App\Http\Controllers\Orchid\MoveController;
use App\Http\Controllers\Orchid\MovementController;
use App\Http\Controllers\Orchid\ObservationController;
use App\Http\Controllers\Orchid\PhotoAnalysisController;
use App\Http\Controllers\Orchid\PhotoController;
use App\Http\Controllers\Orchid\PlantController;
use App\Http\Controllers\Orchid\PushSubscriptionController;
use App\Http\Controllers\Orchid\RepottingController;
use App\Http\Controllers\Orchid\SiteWeatherController;
use App\Http\Controllers\Orchid\WateringProposalController;
use App\Http\Controllers\Orchid\WateringRecordController;
use App\Http\Controllers\Orchid\ZoneController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/logout', [AuthController::class, 'logout'])
    ->middleware('auth:sanctum');
Route::get('/auth/me', [AuthController::class, 'me'])
    ->middleware('auth:sanctum');

Route::prefix('orchid')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/push/public-key', [PushSubscriptionController::class, 'publicKey']);
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/push/subscriptions/{subscriptionId}', [PushSubscriptionController::class, 'destroy'])->where('subscriptionId', '[0-9]{1,18}');
    Route::get('/care-proposals', 'App\\Http\\Controllers\\Orchid\\CareProposalController');
    Route::patch('/sites/{siteId}/coordinates', [SiteWeatherController::class, 'updateCoordinates'])->whereNumber('siteId');
    Route::get('/sites/{siteId}/weather', [SiteWeatherController::class, 'show'])->whereNumber('siteId');
    Route::post('/zones', [ZoneController::class, 'store']);
    Route::post('/plants', [PlantController::class, 'store']);
    Route::get('/plants', [PlantController::class, 'search']);
    Route::patch('/plants/{plantId}/identity', [PlantController::class, 'identify'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/moves', [MoveController::class, 'store'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/moisture-checks', [MoistureCheckController::class, 'store'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/observations', [ObservationController::class, 'store'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/photos', [PhotoController::class, 'store'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/repotting-proposal', [RepottingController::class, 'show'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/repottings', [RepottingController::class, 'index'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/repottings', [RepottingController::class, 'store'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/movement-proposal', [MovementController::class, 'show'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/fertilizing-proposal', [FertilizingController::class, 'show'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/fertilizations', [FertilizingController::class, 'index'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/fertilizations', [FertilizingController::class, 'store'])->whereNumber('plantId');
    Route::post('/plants/{plantId}/waterings', [WateringRecordController::class, 'store'])->whereNumber('plantId');
    Route::get('/plants/{plantId}/watering-proposal', [WateringProposalController::class, 'show'])
        ->whereNumber('plantId');
    Route::get('/plants/{plantId}/photos/{photoId}/analyses', [PhotoAnalysisController::class, 'show'])
        ->whereNumber(['plantId', 'photoId']);
    Route::post('/plants/{plantId}/photos/{photoId}/analyses', [PhotoAnalysisController::class, 'store'])
        ->whereNumber(['plantId', 'photoId']);
    Route::patch('/plants/{plantId}/photos/{photoId}/analyses/{analysisId}', [PhotoAnalysisController::class, 'update'])
        ->whereNumber(['plantId', 'photoId', 'analysisId']);
});
