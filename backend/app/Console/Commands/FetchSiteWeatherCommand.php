<?php

namespace App\Console\Commands;

use App\Application\UseCases\Orchid\SiteWeather;
use Illuminate\Console\Command;

final class FetchSiteWeatherCommand extends Command
{
    protected $signature = 'orchid:fetch-site-weather';

    protected $description = 'Fetch hourly forecasts for sites with coordinates';

    public function handle(SiteWeather $weather): int
    {
        $failures = $weather->refreshAll();
        if ($failures > 0) {
            $this->error("Forecast fetch failed for {$failures} site(s).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
