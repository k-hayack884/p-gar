<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkDateRangeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_record_endpoints_use_the_shared_range_policy(): void
    {
        foreach ([
            app_path('Http/Controllers/Orchid/WateringRecordController.php'),
            app_path('Http/Controllers/Orchid/FertilizingController.php'),
            app_path('Http/Controllers/Orchid/RepottingController.php'),
            app_path('Infrastructure/Repositories/MoveEloquentRepository.php'),
        ] as $file) {
            $source = file_get_contents($file);
            self::assertStringContainsString('use App\\Support\\WorkDateRange;', $source);
            self::assertStringContainsString('WorkDateRange::validate(', $source);
        }
    }

    public function test_boundaries_and_extreme_dates_for_all_record_apis(): void
    {
        $now = Carbon::parse('2026-11-25 12:00:00', 'Asia/Tokyo');
        $this->travelTo($now);
        $user = UserFactory::new()->create();
        $this->actingAs($user);
        $site = Site::query()->create(['user_id' => $user->id, 'name' => 'site']);
        $zone = Zone::query()->create(['user_id' => $user->id, 'site_id' => $site->id, 'name' => 'zone', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE]);
        $plant = Plant::query()->create(['user_id' => $user->id, 'zone_id' => $zone->id, 'name' => 'orchid', 'category' => 'phalaenopsis']);

        foreach (['waterings', 'fertilizations', 'repottings', 'moves'] as $api) {
            $field = $api === 'moves' ? 'moved_at' : 'worked_at';
            $url = "/api/orchid/plants/{$plant->id}/{$api}";
            foreach ([0, -30 * 86400, 300, 301, -30 * 86400 - 1] as $seconds) {
                $date = $now->copy()->addSeconds($seconds);
                $payload = [$field => $api === 'waterings' ? $date->toIso8601String() : $date->toDateTimeString()];
                $payload += match ($api) {
                    'waterings', 'repottings' => ['client_uuid' => (string) Str::uuid()],
                    'fertilizations' => ['client_uuid' => (string) Str::uuid(), 'product_key' => 'hyponex_orchid', 'quantity' => '1mL'],
                    default => ['zone_id' => $zone->id],
                };
                $response = $this->postJson($url, $payload);
                if ($seconds >= -30 * 86400 && $seconds <= 300) {
                    $response->assertCreated();
                    if ($api !== 'moves' && $seconds === -30 * 86400) {
                        $this->travelTo($now->copy()->addSecond());
                        $this->postJson($url, $payload)->assertOk();
                        $this->travelTo($now);
                    }
                } else {
                    $response->assertUnprocessable()->assertJsonValidationErrors($field);
                }
            }
            foreach (['1000-01-01 00:00:00', '9999-01-01 00:00:00'] as $date) {
                $payload = [$field => $api === 'waterings' ? str_replace(' ', 'T', $date).'+09:00' : $date];
                $payload += match ($api) {
                    'waterings', 'repottings' => ['client_uuid' => (string) Str::uuid()],
                    'fertilizations' => ['client_uuid' => (string) Str::uuid(), 'product_key' => 'hyponex_orchid', 'quantity' => '1mL'],
                    default => ['zone_id' => $zone->id],
                };
                $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
    }

    public function test_date_only_uses_midnight_jst_for_range(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 12:00:00', 'Asia/Tokyo'));
        $user = UserFactory::new()->create();
        $this->actingAs($user);
        $site = Site::query()->create(['user_id' => $user->id, 'name' => 'site']);
        $zone = Zone::query()->create(['user_id' => $user->id, 'site_id' => $site->id, 'name' => 'zone', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE]);
        $plant = Plant::query()->create(['user_id' => $user->id, 'zone_id' => $zone->id, 'name' => 'orchid', 'category' => 'phalaenopsis']);
        foreach (['fertilizations', 'repottings'] as $api) {
            $extra = $api === 'fertilizations' ? ['product_key' => 'hyponex_orchid', 'quantity' => '1mL'] : [];
            $url = "/api/orchid/plants/{$plant->id}/{$api}";
            $this->postJson($url, ['worked_at' => '2026-11-25'] + $extra)->assertCreated();
            $this->postJson($url, ['worked_at' => '2026-10-26'] + $extra)->assertUnprocessable()->assertJsonValidationErrors('worked_at');
        }
    }
}
