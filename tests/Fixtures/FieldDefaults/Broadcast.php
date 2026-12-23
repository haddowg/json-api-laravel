<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FieldDefaults;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int                             $id
 * @property string                          $label
 * @property bool|null                       $public
 * @property \Illuminate\Support\Carbon|null $opens_on
 * @property \Illuminate\Support\Carbon|null $closes_on
 * @property \Illuminate\Support\Carbon|null $embargoed_at
 */
final class Broadcast extends Model
{
    public $timestamps = false;

    protected $table = 'fd_broadcasts';

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = ['public' => 'boolean', 'opens_on' => 'date', 'closes_on' => 'date', 'embargoed_at' => 'datetime'];
}
