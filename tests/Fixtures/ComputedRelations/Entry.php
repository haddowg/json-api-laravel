<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int    $id
 * @property int    $import_id
 * @property string $label
 */
final class Entry extends Model
{
    protected $table = 'cr_entries';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
