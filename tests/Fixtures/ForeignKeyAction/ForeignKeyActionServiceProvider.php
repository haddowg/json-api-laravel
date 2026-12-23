<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ForeignKeyAction;

use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\ForeignKey\Domain\FkMember;
use Workbench\App\ForeignKey\Domain\FkTeam;
use Workbench\App\ForeignKey\FkMemberResource;

/**
 * Teams Red, holding Ada, and Blue, holding nobody, in memory.
 */
final class ForeignKeyActionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([FilteredTeamResource::class, FkMemberResource::class, TallyTeamsAction::class]);

        $red = new FkTeam('1', 'Red');
        JsonApi::provider(new InMemoryDataProvider('fk-teams', ['1' => $red, '2' => new FkTeam('2', 'Blue')]));
        JsonApi::provider(new InMemoryDataProvider('fk-members', ['1' => new FkMember('1', 'Ada', $red)]));
    }
}
