<?php

namespace Tests\Unit;

use App\Services\Platforms\TikTokPublishService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * https://developers.tiktok.com/doc/content-posting-api-media-transfer-guide
 */
class TikTokChunkPlanTest extends TestCase
{
    private const MB = 1024 * 1024;

    /** file size, chunk_size, total_chunk_count, size of the last chunk (bytes) */
    public static function sizes(): array
    {
        return [
            '4 MB' => [4 * self::MB, 4 * self::MB, 1, 4 * self::MB],
            '64 MB' => [64 * self::MB, 64 * self::MB, 1, 64 * self::MB],
            '64 MB + 1 byte' => [64 * self::MB + 1, 10 * self::MB, 6, 14 * self::MB + 1],
            '65 MB' => [65 * self::MB, 10 * self::MB, 6, 15 * self::MB],
            '100 MB' => [100 * self::MB, 10 * self::MB, 10, 10 * self::MB],
            '150 MB' => [150 * self::MB, 10 * self::MB, 15, 10 * self::MB],
            '149.9 MB' => [157181542, 10 * self::MB, 14, 157181542 - 130 * self::MB],
        ];
    }

    #[DataProvider('sizes')]
    public function test_chunks_follow_tiktoks_rules(int $size, int $chunkSize, int $count, int $lastSize): void
    {
        $plan = TikTokPublishService::chunkPlan($size);

        $this->assertSame($chunkSize, $plan['chunk_size']);
        $this->assertSame($count, $plan['total_chunk_count']);
        $this->assertSame(intdiv($size, $plan['chunk_size']), $plan['total_chunk_count'], 'count is rounded down');
        $this->assertCount($count, $plan['ranges']);

        // The ranges cover the whole file, in order, without gaps or overlaps.
        $next = 0;
        foreach ($plan['ranges'] as $i => [$first, $last]) {
            $this->assertSame($next, $first);
            $length = $last - $first + 1;
            $isLast = $i === $count - 1;
            $this->assertSame($isLast ? $lastSize : $chunkSize, $length);

            if ($count > 1) {
                $this->assertGreaterThanOrEqual(5 * self::MB, $length);
                $this->assertLessThanOrEqual(($isLast ? 128 : 64) * self::MB, $length);
            }
            $next = $last + 1;
        }
        $this->assertSame($size, $next);
    }

    public function test_an_empty_file_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        TikTokPublishService::chunkPlan(0);
    }
}
