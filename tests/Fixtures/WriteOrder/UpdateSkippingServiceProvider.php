<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteOrder;

use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Models\Queue;
use Workbench\App\Models\Song;

/**
 * Writes the positioned queues through {@see UpdateSkippingPersister}.
 */
final class UpdateSkippingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::persister(new UpdateSkippingPersister(['queues' => Queue::class, 'songs' => Song::class]));
    }
}
