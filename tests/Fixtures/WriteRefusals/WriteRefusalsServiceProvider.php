<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals;

use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Wires `notes` over an in-memory provider and the persister `testing.write_refusals`
 * names: `undeclared`, `refuses` or `never`.
 *
 * @internal
 */
final class WriteRefusalsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([NoteResource::class, OwnerResource::class, LabelResource::class]);
        JsonApi::provider(new InMemoryDataProvider(
            'notes',
            ['n1' => new Note('n1', 'Groceries')],
            identify: static fn(object $note): string => $note instanceof Note ? $note->id : '',
        ));

        // Resolved on first use, after the test has set the config.
        $this->app->bind(NotePersister::class, static function ($app): NotePersister {
            /** @var \Illuminate\Contracts\Config\Repository $config */
            $config = $app->make('config');

            return match ($config->get('testing.write_refusals')) {
                'refuses' => new DeclaringNotePersister(true),
                'never' => new DeclaringNotePersister(false),
                default => new NotePersister(),
            };
        });
        JsonApi::persister(NotePersister::class);
    }
}
