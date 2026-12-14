<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Support;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * Asserts that an array, `filter[<key>][]=…` or `filter[<key>][name]=…`, sent to a filter
 * taking a single value is one `400 FILTER_VALUE_INVALID` at `filter[<key>]`.
 */
trait AssertsListRefused
{
    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private static function assertListRefused(TestResponse $response, string $key): void
    {
        $content = (string) $response->getContent();
        Assert::assertSame(400, $response->getStatusCode(), $content);
        Assert::assertCount(1, (array) $response->json('errors'), $content);
        Assert::assertSame('FILTER_VALUE_INVALID', $response->json('errors.0.code'), $content);
        Assert::assertSame('400', $response->json('errors.0.status'), $content);
        Assert::assertSame(\sprintf('filter[%s] takes a single value.', $key), $response->json('errors.0.detail'), $content);
        Assert::assertSame(['parameter' => \sprintf('filter[%s]', $key)], $response->json('errors.0.source'), $content);
    }
}
