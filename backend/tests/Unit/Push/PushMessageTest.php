<?php

namespace Tests\Unit\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushUrgency;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PushMessageTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function invalidTopicProvider(): array
    {
        return [
            'empty' => [''],
            'over 32' => [str_repeat('a', 33)],
            'slash' => ['window/42'],
            'space' => ['window 42'],
            'plus' => ['window+42'],
            'equals' => ['window=42'],
            'multibyte' => ['窓42'],
            'newline' => ["window\n"],
        ];
    }

    #[DataProvider('invalidTopicProvider')]
    public function test_topic_must_be_url_safe_and_at_most_32_characters(string $topic): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PushMessage('{}', Carbon::now(), PushUrgency::High, $topic);
    }

    public function test_topic_boundaries_are_accepted(): void
    {
        foreach (['a', str_repeat('Z', 32), 'A-z_09'] as $topic) {
            $this->assertSame($topic, (new PushMessage('{}', Carbon::now(), PushUrgency::High, $topic))->topic);
        }
    }

    public function test_payload_must_not_be_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PushMessage('', Carbon::now(), PushUrgency::High, 'window-1');
    }

    public function test_ttl_is_clamped_between_60_seconds_and_12_hours(): void
    {
        $now = Carbon::parse('2026-12-15 10:00:00 UTC');
        $ttl = fn (int $seconds): int => (new PushMessage('{}', $now->copy()->addSeconds($seconds), PushUrgency::High, 'w'))->ttlSeconds($now);

        $this->assertSame(60, $ttl(-1));
        $this->assertSame(60, $ttl(59));
        $this->assertSame(60, $ttl(60));
        $this->assertSame(61, $ttl(61));
        $this->assertSame(43199, $ttl(43199));
        $this->assertSame(43200, $ttl(43200));
        $this->assertSame(43200, $ttl(43201));
        $this->assertSame(60, PushMessage::MIN_TTL_SECONDS);
        $this->assertSame(43200, PushMessage::MAX_TTL_SECONDS);
    }
}
