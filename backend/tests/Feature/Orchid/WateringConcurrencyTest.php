<?php

namespace Tests\Feature\Orchid;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WateringConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_parallel_replays_create_one_row_and_return_the_same_record(): void
    {
        $user = UserFactory::new()->create();
        $site = Site::query()->create(['user_id' => $user->id, 'name' => 'site']);
        $zone = Zone::query()->create(['user_id' => $user->id, 'site_id' => $site->id, 'name' => 'zone', 'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE]);
        $plant = Plant::query()->create(['user_id' => $user->id, 'zone_id' => $zone->id, 'name' => 'orchid', 'category' => 'phalaenopsis']);
        $uuid = (string) Str::uuid();
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'error_reporting=8191', base_path('tests/Support/watering_concurrent_request.php'), (string) $plant->id, (string) $user->id, $uuid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            self::assertIsResource($process);
            $ready = fgets($pipes[1]);
            if ($ready !== "ready\n") {
                self::fail('Child failed to start: '.$ready.stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            }
            $children[] = [$process, $pipes];
        }
        foreach ($children as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        $responses = [];
        foreach ($children as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
            $responses[] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        }
        $statuses = array_column($responses, 'status');
        sort($statuses);
        self::assertSame([200, 201], $statuses);
        self::assertSame($responses[0]['body'], $responses[1]['body']);
        $this->assertDatabaseCount('work_logs', 1);
    }
}
