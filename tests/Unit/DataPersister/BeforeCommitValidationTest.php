<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\DataPersister;

use haddowg\JsonApi\Exception\BeforeCommitValidationFailed;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\DataPersister\BeforeCommitValidation;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryStore;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiLaravel\Validation\ValidationFailed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How {@see BeforeCommitValidation} finds the type of an entity a hook queued, and the scopes
 * a write opens.
 *
 * @internal
 */
#[CoversClass(BeforeCommitValidation::class)]
final class BeforeCommitValidationTest extends TestCase
{
    /** @var list<string> */
    public static array $checked = [];

    protected function setUp(): void
    {
        self::$checked = [];
    }

    #[Test]
    public function queueingOutsideAWriteIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('outside a write');

        (new BeforeCommitValidation())->queue(new BcUnitWidget(), null, 'default', $this->createStub(JsonApiRequestInterface::class));
    }

    #[Test]
    public function aQueuedEntityIsCheckedAsTheTypeThatWritesItsClass(): void
    {
        [$validation, $server] = $this->wiring([BcUnitWidgetResource::class => BcUnitWidget::class, BcUnitGadgetResource::class => BcUnitGadget::class]);

        $validation->open(false, true);
        $validation->queue(new BcUnitWidget('7'), $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        try {
            $validation->validate();
            self::fail('The widget passed its check.');
        } catch (BeforeCommitValidationFailed $failed) {
            self::assertSame(['resource' => ['type' => 'bcUnitWidgets', 'id' => '7']], $failed->getErrors()[0]->meta);
        }
        self::assertSame(['7'], self::$checked);
    }

    #[Test]
    public function anEntityACheckQueuesIsNamedByNoOperation(): void
    {
        [$validation, $server] = $this->wiring([BcUnitWidgetResource::class => BcUnitWidget::class, BcUnitGadgetResource::class => BcUnitGadget::class]);

        $validation->open(true, true);
        $validation->atOperation(2);
        $validation->queue(new BcUnitGadget(), $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        try {
            $validation->validate();
            self::fail('The queued widget passed its check.');
        } catch (BeforeCommitValidationFailed $failed) {
            self::assertNull($failed->getErrors()[0]->source);
            self::assertSame(['resource' => ['type' => 'bcUnitWidgets', 'id' => 'queued']], $failed->getErrors()[0]->meta);
        }
    }

    #[Test]
    public function aHandBuiltContextQueuesNothing(): void
    {
        (new HookContext($this->createStub(JsonApiRequestInterface::class), 'default', 'bcUnitWidgets'))->validateBeforeCommit(new BcUnitWidget());

        self::assertSame([], self::$checked);
    }

    #[Test]
    public function aSubclassResolvesToTheTypeMappedToItsParentClass(): void
    {
        $validation = $this->mapped([BcUnitWidgetResource::class => BcUnitBase::class]);

        $this->expectCheckedAs($validation, new BcUnitChild('7'), 'bcUnitWidgets');
    }

    #[Test]
    public function aSubclassResolvesToTheNearestMappedClass(): void
    {
        $validation = $this->mapped([BcUnitWidgetResource::class => BcUnitBase::class, BcUnitGadgetResource::class => BcUnitChild::class]);

        $this->expectCheckedAs($validation, new BcUnitChild('7'), 'bcUnitGadgets');
        $this->expectCheckedAs($validation, new BcUnitBase('8'), 'bcUnitWidgets');
    }

    #[Test]
    public function aClassTwoTypesWriteIsAmbiguous(): void
    {
        [$validation, $server] = $this->wiring([BcUnitWidgetResource::class => BcUnitWidget::class, BcUnitGadgetResource::class => BcUnitWidget::class]);

        $validation->open(false, true);
        $validation->queue(new BcUnitWidget(), $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(BcUnitWidget::class . ' was queued for validation before commit, but the class is written as several JSON:API types (bcUnitWidgets, bcUnitGadgets)');

        $validation->validate();
    }

    #[Test]
    public function aClassNoTypeWritesIsRefused(): void
    {
        [$validation, $server] = $this->wiring([BcUnitGadgetResource::class => BcUnitGadget::class]);

        $validation->open(false, true);
        $validation->queue(new BcUnitWidget(), $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('no JSON:API type writes that class');

        $validation->validate();
    }

    #[Test]
    public function aNestedScopeThatRollsBackDropsWhatItQueued(): void
    {
        [$validation, $server] = $this->wiring([BcUnitWidgetResource::class => BcUnitWidget::class]);
        $request = $this->createStub(JsonApiRequestInterface::class);

        $validation->open(false, true);
        $validation->open(false, true);
        $validation->queue(new BcUnitWidget('1'), $server, 'default', $request);
        $validation->validate();
        $validation->discard();
        $validation->open(false, true);
        $validation->queue(new BcUnitWidget('2'), $server, 'default', $request);
        $validation->commit();

        try {
            $validation->validate();
            self::fail('The widget passed its check.');
        } catch (BeforeCommitValidationFailed) {
        }
        self::assertSame(['2'], self::$checked);
    }

    #[Test]
    public function aCheckOfATypeThatCannotRollBackIsRefused(): void
    {
        [$validation, $server] = $this->wiring([BcUnitWidgetResource::class => BcUnitWidget::class]);

        $validation->open(false, false);
        $validation->queue(new BcUnitWidget('1'), $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The JSON:API type "bcUnitWidgets" is validated before commit, but the write cannot open a transaction');

        $validation->validate();
    }

    /**
     * A collector whose types come from a declared type-to-model map, with no persisters.
     *
     * @param array<class-string<AbstractResource>, class-string> $resources each resource and its declared model
     *
     * @return array{BeforeCommitValidation, Server}
     */
    private function mapped(array $resources): array
    {
        $server = new Server();
        $map = [];
        foreach ($resources as $resource => $class) {
            $server = $server->register($resource);
            $map[$resource::$type] = $class;
        }

        return [new BeforeCommitValidation(null, new DataPersisterRegistry([]), static fn(): Server => $server, static fn(): array => $map), $server];
    }

    /**
     * @param array{BeforeCommitValidation, Server} $wiring
     */
    private function expectCheckedAs(array $wiring, BcUnitBase $entity, string $type): void
    {
        [$validation, $server] = $wiring;
        $validation->reset();
        $validation->open(false, true);
        $validation->queue($entity, $server, 'default', $this->createStub(JsonApiRequestInterface::class));

        try {
            $validation->validate();
            self::fail('The entity passed its check.');
        } catch (BeforeCommitValidationFailed $failed) {
            self::assertSame(['resource' => ['type' => $type, 'id' => $entity->id]], $failed->getErrors()[0]->meta);
        }
    }

    /**
     * @param array<class-string<AbstractResource>, class-string> $resources each resource and the class its persister writes
     *
     * @return array{BeforeCommitValidation, Server}
     */
    private function wiring(array $resources): array
    {
        $server = new Server();
        $persisters = [];
        foreach ($resources as $resource => $class) {
            $server = $server->register($resource);
            $persisters[] = new InMemoryDataPersister($resource::$type, new InMemoryStore(), static fn(): object => new $class());
        }

        return [new BeforeCommitValidation(null, new DataPersisterRegistry($persisters), static fn(): Server => $server), $server];
    }
}

final class BcUnitWidget
{
    public function __construct(public string $id = '') {}
}

class BcUnitBase
{
    public function __construct(public string $id = '') {}
}

class BcUnitChild extends BcUnitBase {}

final class BcUnitGadget
{
    public string $id = '';
}

final class BcUnitWidgetResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public static string $type = 'bcUnitWidgets';

    public function fields(): array
    {
        return [Id::make()];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        \assert($entity instanceof BcUnitWidget || $entity instanceof BcUnitBase);
        BeforeCommitValidationTest::$checked[] = $entity->id;

        throw new ValidationFailed([new \haddowg\JsonApi\Schema\Error\Error(status: '422', detail: 'Refused.')]);
    }
}

final class BcUnitGadgetResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public static string $type = 'bcUnitGadgets';

    public function fields(): array
    {
        return [Id::make()];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        if ($entity instanceof BcUnitBase) {
            throw new ValidationFailed([new \haddowg\JsonApi\Schema\Error\Error(status: '422', detail: 'Refused.')]);
        }

        $context->validateBeforeCommit(new BcUnitWidget('queued'));
    }
}
