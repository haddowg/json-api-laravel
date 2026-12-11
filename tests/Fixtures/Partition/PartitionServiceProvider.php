<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\Partition;

use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves {@see PartitionedArticleResource} from the in-memory provider.
 */
final class PartitionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([PartitionedArticleResource::class]);

        JsonApi::provider(new InMemoryDataProvider('articles', [
            '1' => new PartitionArticle('1', 'Delta', 'news'),
            '2' => new PartitionArticle('2', 'Alpha', 'news'),
            '3' => new PartitionArticle('3', 'Charlie', 'guides'),
            '4' => new PartitionArticle('4', 'Bravo', 'news'),
        ], identify: static fn(object $article): string => $article instanceof PartitionArticle ? $article->id : ''));
    }
}
