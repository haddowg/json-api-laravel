<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\DataProvider\Eloquent;

use haddowg\JsonApi\Exception\CursorStale;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\CursorQuery;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('spec:pagination')]
final class CursorQueryTest extends TestCase
{
    #[Test]
    public function aValueTheDatabaseRefusesMakesTheCursorStale(): void
    {
        $this->expectException(CursorStale::class);
        CursorQuery::run(static fn() => throw self::refused('22P02', 7), static fn(): array => [], 'page[before]');
    }

    #[Test]
    public function aDateMySqlRefusesMakesTheCursorStale(): void
    {
        $this->expectException(CursorStale::class);
        CursorQuery::run(static fn() => throw self::refused('HY000', 1525), static fn(): array => [], 'page[after]');
    }

    #[Test]
    public function aValueRefusedWithoutTheCursorTooKeepsItsError(): void
    {
        $refused = self::refused('22P02', 7);
        $this->expectExceptionObject($refused);
        CursorQuery::run(static fn() => throw $refused, static fn() => throw self::refused('22P02', 7), 'page[after]');
    }

    #[Test]
    public function anyOtherErrorKeepsItself(): void
    {
        $missing = self::refused('42P01', 7);
        $this->expectExceptionObject($missing);
        CursorQuery::run(static fn() => throw $missing, static fn() => self::fail('The page is not read again.'), 'page[after]');
    }

    private static function refused(string $state, int $code): QueryException
    {
        $error = new \PDOException('refused');
        $error->errorInfo = [$state, $code, 'refused'];
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($error, $state);

        return new QueryException('testing', 'select 1', [], $error);
    }
}
