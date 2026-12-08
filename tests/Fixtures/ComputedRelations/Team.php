<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int    $id
 * @property string $name
 */
final class Team extends Model
{
    protected $table = 'cr_teams';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
