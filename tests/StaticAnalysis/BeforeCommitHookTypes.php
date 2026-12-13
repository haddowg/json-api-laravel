<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\StaticAnalysis;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiLaravel\Validation\ValidationFailed;

/**
 * Never executed. A resource implementing the before-commit hooks on an Eloquent model, as an
 * application writes one, analysed by phpstan-hooks.neon.
 */
final class BeforeCommitHookTypes extends AbstractResource implements ValidatesBeforeCommitInterface, NamesParentsToValidateInterface
{
    public static string $type = 'hookAlbums';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            BelongsTo::make('parent', 'hookAlbums'),
        ];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        if (!$entity instanceof HookAlbum || $entity->children()->count() < 100) {
            return;
        }

        throw new ValidationFailed([new Error(
            status: '422',
            title: 'Unprocessable Entity',
            detail: \sprintf('The %s album has too many children.', $context->type),
            source: ErrorSource::fromPointer('/data/relationships/children'),
        )]);
    }

    /**
     * @return iterable<HookAlbum>
     */
    public function parentsToValidate(object $entity, HookContext $context): iterable
    {
        if ($entity instanceof HookAlbum && $entity->parent !== null) {
            $context->validateBeforeCommit($entity->parent);

            yield $entity->parent;
        }
    }

    public static function queueFromAction(ActionContext $context): void
    {
        $album = $context->entity();
        if ($album instanceof HookAlbum) {
            $context->validateBeforeCommit($album);
        }
    }
}
