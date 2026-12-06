<?php

putenv('APP_ENV=testing');
putenv('DB_CONNECTION=mysql');
putenv('DB_DATABASE=p_gar_test');
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$request = Illuminate\Http\Request::create('/api/orchid/plants/'.$argv[1].'/waterings', 'POST', [], [], [], [
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
], json_encode(['worked_at' => '2026-11-25T00:00:00+09:00', 'client_uuid' => $argv[3]], JSON_THROW_ON_ERROR));
$app->instance('request', $request);
$app['auth']->guard('sanctum')->setUser(App\Infrastructure\Models\User::query()->findOrFail($argv[2]));
fwrite(STDOUT, "ready\n");
fgets(STDIN);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR)."\n";
$kernel->terminate($request, $response);
