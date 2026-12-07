<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Remote\RemoteRelationValidator;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\DataProvider\RemoteDataProvider;

/**
 * The checks `jsonapi:optimize` runs over a server's relations to remote types: core's
 * {@see RemoteRelationValidator} refuses a writable relation to a remote type, a foreign key
 * its owner can't filter by, and `admitsLinkage()` on a relation to no remote type. A to-many
 * read through a foreign key into a remote type needs a paginator, since its owner answers a
 * page at a time and reading it whole would silently stop at the owner's default page size.
 * And one paged by cursor needs an owner that offers cursor pages, since no later page could
 * be asked for otherwise.
 */
final class RemoteRelationGuard
{
    /**
     * Every problem with `$server`'s relations to remote types, empty when there is none.
     *
     * @return list<string>
     */
    public static function problems(Server $server, string $serverName): array
    {
        if ($server->remoteTypes() === []) {
            return [];
        }

        $problems = [];
        try {
            RemoteRelationValidator::validateServer($server);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }

        foreach ($server->resources()->types() as $type) {
            if (!$server->hasResourceFor($type)) {
                continue;
            }

            foreach ($server->resourceFor($type)->allFields() as $field) {
                if (!$field instanceof RelationInterface || !$field->isToMany() || ForeignKey::nameOf($field) === null) {
                    continue;
                }
                $relatedType = $field->relatedTypes()[0] ?? null;
                $descriptor = $relatedType !== null ? $server->resources()->remoteType($relatedType) : null;
                if ($descriptor === null) {
                    continue;
                }

                $paginator = $server->linkagePaginator($field);
                if ($paginator === null) {
                    $problems[] = \sprintf(
                        'Relation "%s" on type "%s" (server "%s") reads the remote type "%s" through a foreign key without a paginator. Its owner answers a page at a time, so give the relation or the server a paginator rather than read every member.',
                        $field->name(),
                        $type,
                        $serverName,
                        $descriptor->type,
                    );
                } elseif ($paginator instanceof CursorPaginator && !RemoteDataProvider::pagesByCursor($descriptor)) {
                    $problems[] = \sprintf(
                        'Relation "%s" on type "%s" (server "%s") pages the remote type "%s" by cursor, which its owner doesn\'t offer. Page it by number or offset.',
                        $field->name(),
                        $type,
                        $serverName,
                        $descriptor->type,
                    );
                }
            }
        }

        return $problems;
    }
}
