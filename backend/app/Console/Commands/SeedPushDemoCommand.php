<?php

namespace App\Console\Commands;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Domain\Orchid\TemperatureAlertRules;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Clients\GeminiAlertDecisionClient;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class SeedPushDemoCommand extends Command
{
    private const MARKER = 'orchid:seed-push-demo:v1';

    protected $signature = 'orchid:seed-push-demo
        {--email=demo@example.test : Demo account email}
        {--password= : Password for a new account}
        {--hold-ai : Verify the seeded window with the AI client unconfigured}
        {--clean : Remove demo rows for this account}';

    protected $description = 'Seed local orchid data for testing a cold push alert';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('This command is available only in the local environment.');

            return self::FAILURE;
        }

        $email = (string) $this->option('email');
        if ($this->option('clean')) {
            DB::transaction(fn () => $this->clean($email));

            return self::SUCCESS;
        }

        $requestedPassword = $this->option('password');
        if ($requestedPassword === '') {
            $this->error('The password must not be empty.');

            return self::FAILURE;
        }

        $now = CarbonImmutable::now(JapanTime::TIMEZONE);
        [$user, $site, $zone, $plant, $generatedPassword] = DB::transaction(function () use ($email, $now, $requestedPassword): array {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            $generatedPassword = null;
            if ($user === null) {
                $password = $requestedPassword ?? ($generatedPassword = Str::random(32));
                $user = User::query()->create(['email' => $email, 'name' => self::MARKER, 'password' => bcrypt($password)]);
            }

            $site = Site::query()->firstOrCreate(
                ['user_id' => $user->id, 'memo' => self::MARKER],
                ['name' => 'Orchid Push Demo', 'latitude' => 35.681236, 'longitude' => 139.767125],
            );
            $zone = Zone::query()->firstOrCreate(
                ['site_id' => $site->getKey(), 'user_id' => $user->id, 'memo' => self::MARKER],
                ['name' => 'Demo outdoor shade', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => 'outdoor_shade'],
            );
            $plant = Plant::withTrashed()->updateOrCreate(
                ['zone_id' => $zone->getKey(), 'user_id' => $user->id, 'memo' => self::MARKER],
                ['name' => 'Demo cattleya', 'category' => 'cattleya', 'deleted_at' => null],
            );

            $hourly = [];
            for ($offset = 1; $offset <= 30; $offset++) {
                $hourly[] = [
                    'time' => $now->startOfHour()->addHours($offset)->format('Y-m-d\TH:i'),
                    'temperature_2m' => $offset >= 15 && $offset <= 18 ? 5 : 21,
                    'precipitation' => 0,
                    'relative_humidity_2m' => 65,
                    'wind_gusts_10m' => 12,
                ];
            }
            DB::table('site_weather_forecasts')->updateOrInsert(['site_id' => $site->getKey()], [
                'hourly' => json_encode($hourly, JSON_THROW_ON_ERROR),
                'last_success_at' => $now->format('Y-m-d H:i:s.u'),
                'last_failure_at' => null,
            ]);

            return [$user, $site, $zone, $plant, $generatedPassword];
        }, 3);

        if ($generatedPassword !== null) {
            $this->line('Generated password: '.$generatedPassword);
        }
        $this->line("user_id={$user->id} site_id={$site->getKey()} zone_id={$zone->getKey()} plant_id={$plant->id}");
        if ($this->option('hold-ai')) {
            $evaluator = new AlertEvaluator(app(TemperatureAlertRules::class), new GeminiAlertDecisionClient(null, null, null));
            $result = $evaluator->windowsFor(new UserId($user->id), $now);
            $coldWindows = array_filter($result['windows'], fn (array $window): bool => $window['site_id'] === $site->getKey() && $window['kind'] === 'cold');
            if (count($coldWindows) !== 1) {
                $this->error('Expected one cold demo window.');

                return self::FAILURE;
            }
            if ($now->hour >= 22 || $now->hour < 7) {
                $this->warn('夜間（22:00〜07:00）のため通知は保留される。07:00 以降にもう一度 seed してから dispatch すること');
            } else {
                $this->info('Verified one cold demo window with AI on hold.');
            }
        }

        return self::SUCCESS;
    }

    private function clean(string $email): void
    {
        $user = User::query()->where('email', $email)->lockForUpdate()->first();
        if ($user === null) {
            return;
        }

        foreach (Site::query()->where('user_id', $user->id)->where('memo', self::MARKER)->lockForUpdate()->get() as $site) {
            foreach (Zone::query()->where('site_id', $site->id)->where('user_id', $user->id)->where('memo', self::MARKER)->lockForUpdate()->get() as $zone) {
                foreach (Plant::withTrashed()->where('zone_id', $zone->id)->where('user_id', $user->id)->where('memo', self::MARKER)->lockForUpdate()->get() as $plant) {
                    $this->deleteIfUnreferenced('plants', $plant->id);
                }
                $this->deleteIfUnreferenced('zones', $zone->id);
            }
            DB::table('site_weather_forecasts')->where('site_id', $site->id)->delete();
            $this->deleteIfUnreferenced('sites', $site->id);
        }

        if ($user->name === self::MARKER && ! DB::table('sessions')->where('user_id', $user->id)->exists()) {
            $this->deleteIfUnreferenced('users', $user->id);
        }
    }

    private function deleteIfUnreferenced(string $table, int $id): void
    {
        // Avoid cascades into rows created independently of this command.
        foreach (Schema::getTableListing() as $dependentTable) {
            foreach (Schema::getForeignKeys($dependentTable) as $foreignKey) {
                if ($foreignKey['foreign_table'] === $table && $foreignKey['foreign_columns'] === ['id']
                    && DB::table($dependentTable)->where($foreignKey['columns'][0], $id)->exists()) {
                    $this->warn("Retained {$table} row {$id} because it is in use.");

                    return;
                }
            }
        }

        DB::table($table)->where('id', $id)->delete();
    }
}
