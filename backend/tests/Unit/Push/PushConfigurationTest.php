<?php

namespace Tests\Unit\Push;

use Tests\TestCase;

class PushConfigurationTest extends TestCase
{
    private const VARIABLES = [
        'WEB_PUSH_PUBLIC_KEY' => 'public_key',
        'WEB_PUSH_PRIVATE_KEY' => 'private_key',
        'WEB_PUSH_SUBJECT' => 'subject',
    ];

    public function test_services_config_reads_each_web_push_variable(): void
    {
        $names = array_keys(self::VARIABLES);
        $previous = array_map(fn (string $name) => $_SERVER[$name] ?? null, $names);
        try {
            foreach ($names as $name) {
                $_SERVER[$name] = "value-of-{$name}";
            }

            $services = require config_path('services.php');
        } finally {
            foreach (array_combine($names, $previous) as $name => $value) {
                if ($value === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $value;
                }
            }
        }

        foreach (self::VARIABLES as $name => $key) {
            $this->assertSame("value-of-{$name}", $services['web_push'][$key]);
        }
        $this->assertSame(array_values(self::VARIABLES), array_keys($services['web_push']));
    }

    public function test_env_example_lists_each_web_push_variable_once_and_empty(): void
    {
        $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES);

        foreach (array_keys(self::VARIABLES) as $name) {
            $this->assertSame(1, count(array_filter($lines, fn (string $line): bool => $line === "{$name}=")), $name);
        }
    }
}
