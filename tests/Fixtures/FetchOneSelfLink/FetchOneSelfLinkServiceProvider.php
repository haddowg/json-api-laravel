<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * The fetch-one `self` link suite, on Eloquent or the in-memory witness by
 * `fetch_one_self_link.store`. Note 1 carries stamp 1. On Eloquent the two singletons read
 * the notes table and the badges the stamps table.
 */
final class FetchOneSelfLinkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([
            FoNoteResource::class,
            FoStampResource::class,
            FoReceiptResource::class,
            FoProfileResource::class,
            FoSettingsResource::class,
            FoBadgeResource::class,
            FoBadgeArchiveResource::class,
        ]);

        if (config('fetch_one_self_link.store') === 'memory') {
            $stamp = new FoRecord('1', label: 'paid');
            $this->inMemory('foStamps', ['1' => $stamp]);
            $this->inMemory('foNotes', ['1' => new FoRecord('1', 'first', stamp: $stamp)]);
            $this->inMemory('foReceipts', []);
            $this->inMemory('foProfiles', ['1' => new FoRecord('1', 'mine')]);
            $this->inMemory('foSettings', ['1' => new FoRecord('1', 'mine')]);
            $this->inMemory('foBadges', ['1' => new FoRecord('1', label: 'gold')]);

            return;
        }

        $models = [
            'foNotes' => FoNote::class,
            'foStamps' => FoStamp::class,
            'foReceipts' => FoReceipt::class,
            'foProfiles' => FoNote::class,
            'foSettings' => FoNote::class,
            'foBadges' => FoStamp::class,
        ];
        JsonApi::provider(new EloquentDataProvider($models), priority: -128);
        JsonApi::persister(new EloquentDataPersister($models), priority: -128);
    }

    public static function migrate(): void
    {
        Schema::create('fo_stamps', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('label')->default('');
        });
        Schema::create('fo_notes', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body')->default('');
            $table->unsignedInteger('stamp_id')->nullable();
        });
        Schema::create('fo_receipts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body')->default('');
            $table->unsignedInteger('note_id')->nullable();
        });
        DB::table('fo_stamps')->insert(['id' => 1, 'label' => 'paid']);
        DB::table('fo_notes')->insert(['id' => 1, 'body' => 'first', 'stamp_id' => 1]);
    }

    /**
     * @param array<array-key, FoRecord> $rows
     */
    private function inMemory(string $type, array $rows): void
    {
        $provider = new InMemoryDataProvider(
            $type,
            $rows,
            identify: static function (object $row): string {
                $id = Accessor::get($row, 'id');

                return \is_scalar($id) ? (string) $id : '';
            },
            assignId: static function (object $row, string $id): void {
                Accessor::set($row, 'id', $id);
            },
        );
        JsonApi::provider($provider);
        JsonApi::persister(new InMemoryDataPersister($type, $provider->store(), static fn(): FoRecord => new FoRecord()));
    }
}
