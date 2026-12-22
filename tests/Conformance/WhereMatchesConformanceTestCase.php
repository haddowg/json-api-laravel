<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters\MatchFiltersServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * `WhereMatches` toggles and `WhereColumn` comparisons over the tracks of
 * {@see MatchFiltersServiceProvider}, asserted identically on the in-memory witness and the
 * reference Eloquent provider. Label 2, the label of track 3's album, is hidden.
 */
abstract class WhereMatchesConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    private const array ALL = ['1', '2', '3', '4', '5', '6'];

    /**
     * Each toggle's tracks for `true`.
     */
    private const array TOGGLES = [
        'orphaned' => ['5'],
        // A missing take on either side leaves the comparison unknown, so tracks 3 and 4 fall under false.
        'remixed' => ['2', '5'],
        'archivedAlbum' => ['3'],
        // Track 3's label is hidden, so it falls under false.
        'labelVisible' => ['1', '2', '4'],
        'namedAfterLabel' => ['1', '2', '4'],
        // Only the lead track itself is titled as its album's lead.
        'leadTrack' => ['2'],
        'blueOrOrphan' => ['1', '2', '5'],
    ];

    /**
     * `eloquent` or `memory`.
     */
    abstract protected function store(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('match_filters.store', $this->store());

        return [JsonApiServiceProvider::class, MatchFiltersServiceProvider::class];
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function trueKeepsTheRowsEveryChildMatchesAndFalseEveryOther(): void
    {
        foreach (self::TOGGLES as $key => $matching) {
            self::assertSame($matching, $this->trackIds('filter[' . $key . ']=true'), $key . '=true');
            self::assertSame(\array_values(\array_diff(self::ALL, $matching)), $this->trackIds('filter[' . $key . ']=false'), $key . '=false');
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function theBooleanVocabularyReadsEitherValue(): void
    {
        self::assertSame(['5'], $this->trackIds('filter[orphaned]=1'));
        self::assertSame(['1', '2', '3', '4', '6'], $this->trackIds('filter[orphaned]=no'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aValueThatIsNotOneBooleanIsABadRequest(): void
    {
        foreach (['filter[orphaned]=maybe', 'filter[orphaned]=true,false', 'filter[orphaned][]=true'] as $query) {
            $response = $this->get('/api/mfTracks?' . $query, ['Accept' => self::MEDIA_TYPE]);
            self::assertSame(400, $response->getStatusCode(), $query . ': ' . $response->getContent());
            self::assertSame(['parameter' => 'filter[orphaned]'], $response->json('errors.0.source'), $query);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aToggleInsideAGroupReadsTheGroupsValueAndNamesItsKey(): void
    {
        self::assertSame(['5'], $this->trackIds('filter[orphanedOr]=true'));
        self::assertSame(['1', '2', '3', '4', '6'], $this->trackIds('filter[orphanedOr]=false'));

        $response = $this->get('/api/mfTracks?filter[orphanedOr]=maybe', ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['parameter' => 'filter[orphanedOr]'], $response->json('errors.0.source'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aToggleCombinesWithOtherFilters(): void
    {
        self::assertSame(['2'], $this->trackIds('filter[remixed]=true&filter[labelVisible]=true'));
        self::assertSame(['1', '4'], $this->trackIds('filter[remixed]=false&filter[labelVisible]=true'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aColumnComparisonIsPresenceTriggered(): void
    {
        self::assertSame(['2', '5'], $this->trackIds('filter[unmastered]=anything'));
        self::assertSame(['2', '5'], $this->trackIds('filter[unmastered]='));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aColumnComparedThroughAPathMatchesOnlyRowsTheScopeAdmits(): void
    {
        self::assertSame(['1', '2', '4'], $this->trackIds('filter[afterLabel]'));
        // Only Moonlight sorts before its label, Verve, which is hidden.
        self::assertSame([], $this->trackIds('filter[beforeLabel]'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aColumnComparedThroughAPathReadsTheColumnTheReachedFieldIsStoredIn(): void
    {
        self::assertSame(['1', '2', '4'], $this->trackIds('filter[afterImprint]'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function twoRelationsCompareTheRelatedRowsAsTheirForeignKeysDo(): void
    {
        // Track 4 follows its original, track 1; track 6 follows track 4, a take of track 1.
        self::assertSame(['4'], $this->trackIds('filter[followsOriginal]'));
        // Track 3 has an original but follows nothing, so it is unknown and matches neither.
        self::assertSame(['6'], $this->trackIds('filter[awayFromOriginal]'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aPathBackToTheRowsOwnTypeComparesTheRowItStartedFrom(): void
    {
        // Album 1's lead is track 2, so of its tracks only track 2 is titled as the lead.
        self::assertSame(['2'], $this->trackIds('filter[namedAsLead]'));
        // So What sorts after Blue in Green, which it follows, and Outro before So What.
        self::assertSame(['4'], $this->trackIds('filter[afterPrevious]'));
    }

    /**
     * @return list<string>
     */
    protected function trackIds(string $query): array
    {
        $response = $this->get('/api/mfTracks?' . $query, ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(200, $response->getStatusCode(), $query . ': ' . $response->getContent());
        $data = $response->json('data');
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }
        \sort($ids);

        return $ids;
    }
}
