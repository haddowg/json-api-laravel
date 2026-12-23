<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FieldDefaults;

use haddowg\JsonApiLaravel\Event\BeforeCreateEvent;

/**
 * Records the attributes the before-create hook's request carries.
 */
final class BeforeCreateRecorder
{
    /**
     * @var array<array-key, mixed>
     */
    public static array $attributes = [];

    public function handle(BeforeCreateEvent $event): void
    {
        self::$attributes = $event->request->getResourceAttributes();
    }
}
