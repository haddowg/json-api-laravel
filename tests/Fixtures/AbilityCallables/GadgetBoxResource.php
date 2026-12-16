<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Filter\WhereThrough;

/**
 * Boxes filtered through the gadget each holds, one box type per kind of gadget so each list's
 * document shows only its own hop's refusal.
 */
abstract class GadgetBoxResource extends AbstractResource
{
    abstract protected function gadgetType(): string;

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('gadget', $this->gadgetType())->nullable(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereThrough::make('gadgetCode', 'gadget.code'),
        ];
    }
}
