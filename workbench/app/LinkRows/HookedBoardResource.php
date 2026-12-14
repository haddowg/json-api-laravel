<?php

declare(strict_types=1);

namespace Workbench\App\LinkRows;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use Workbench\App\Models\Board as BoardModel;
use Workbench\App\Models\BoardItem;

/**
 * The boards again as `hooked-boards`, their `items` declared by the link rows' fields and
 * written by fillUsing(), so the rows drive the reads, `WhereMorph` among them, and the hook
 * every write. The hook records each call.
 */
final class HookedBoardResource extends AbstractResource
{
    public static string $type = 'hooked-boards';

    /**
     * Each fill hook call, as the mode it was handed and the sent `type:id` keys.
     *
     * @var list<array{0: ?Mode, 1: list<string>}>
     */
    public static array $fills = [];

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            MorphToMany::make('items', ['notes', 'photos'])
                ->storedAs('boardItems')
                ->through(BoardItem::class)
                // `note` is a legacy stored value the hook never writes; it still reads as a note.
                ->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id', typeMap: ['notes' => 'notes', 'note' => 'notes', 'photos' => 'photos'])
                ->fields(Integer::make('position'), Str::make('label')->nullable())
                ->positionedBy('position')
                ->fillUsing(static function (mixed $board, mixed $linkage, array $data): mixed {
                    \assert($linkage instanceof ToManyRelationship);
                    $mode = $data['mode'] ?? null;
                    \assert($mode === null || $mode instanceof Mode);
                    self::$fills[] = [$mode, \array_values(\array_map(static fn($identifier): string => $identifier->type . ':' . $identifier->id, $linkage->resourceIdentifiers))];
                    // A new Eloquent board has no key yet, so its rows are created once it is inserted.
                    if ($board instanceof BoardModel && !$board->exists) {
                        BoardModel::created(static function (BoardModel $created) use ($board, $linkage, $mode): void {
                            if ($created === $board) {
                                BoardResource::fillLooseItems($board, $linkage, $mode ?? Mode::Replace);
                            }
                        });

                        return $board;
                    }
                    BoardResource::fillLooseItems($board, $linkage, $mode ?? Mode::Replace);

                    return $board;
                }),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('item', 'boardItems')];
    }
}
