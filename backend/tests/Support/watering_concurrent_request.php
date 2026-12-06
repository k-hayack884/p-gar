<?php

use App\Infrastructure\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

putenv('APP_ENV=testing');
if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'p_gar_test') {
    throw new RuntimeException('The isolated MySQL test database is required.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
Carbon::setTestNow(Carbon::parse('2026-11-25 01:30:00', 'Asia/Tokyo'));
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'p_gar_test') {
    throw new RuntimeException('The isolated MySQL test database is required.');
}
$request = Request::create('/api/orchid/plants/'.$argv[1].'/waterings', 'POST', [], [], [], [
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
], json_encode(['worked_at' => '2026-11-25T00:00:00+09:00', 'client_uuid' => $argv[3]], JSON_THROW_ON_ERROR));
$app->instance('request', $request);
$app['auth']->guard('sanctum')->setUser(User::query()->findOrFail($argv[2]));
fwrite(STDOUT, "ready\n");
fgets(STDIN);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR)."\n";
$kernel->terminate($request, $response);
