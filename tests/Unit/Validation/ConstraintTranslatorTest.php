<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Validation;

use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\Constraint\After;
use haddowg\JsonApi\Resource\Constraint\AtLeastOneOf;
use haddowg\JsonApi\Resource\Constraint\Before;
use haddowg\JsonApi\Resource\Constraint\Between;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\Each;
use haddowg\JsonApi\Resource\Constraint\EmailFormat;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMax;
use haddowg\JsonApi\Resource\Constraint\ExclusiveMin;
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Constraint\IpFormat;
use haddowg\JsonApi\Resource\Constraint\Max;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MaxLength;
use haddowg\JsonApi\Resource\Constraint\MaxProperties;
use haddowg\JsonApi\Resource\Constraint\Min;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\MinProperties;
use haddowg\JsonApi\Resource\Constraint\MultipleOf;
use haddowg\JsonApi\Resource\Constraint\NotIn;
use haddowg\JsonApi\Resource\Constraint\Pattern;
use haddowg\JsonApi\Resource\Constraint\Sequentially;
use haddowg\JsonApi\Resource\Constraint\SlugFormat;
use haddowg\JsonApi\Resource\Constraint\UlidFormat;
use haddowg\JsonApi\Resource\Constraint\UniqueItems;
use haddowg\JsonApi\Resource\Constraint\UrlFormat;
use haddowg\JsonApi\Resource\Constraint\UuidFormat;
use haddowg\JsonApi\Resource\Constraint\When;
use haddowg\JsonApiLaravel\Validation\Constraint\LaravelRules;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslator;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslatorInterface;
use haddowg\JsonApiLaravel\Validation\Rules\AfterDate;
use haddowg\JsonApiLaravel\Validation\Rules\AtLeastOneOf as AtLeastOneOfRule;
use haddowg\JsonApiLaravel\Validation\Rules\BeforeDate;
use haddowg\JsonApiLaravel\Validation\Rules\BetweenDates;
use haddowg\JsonApiLaravel\Validation\Rules\BlankString;
use haddowg\JsonApiLaravel\Validation\Rules\DistinctArray;
use haddowg\JsonApiLaravel\Validation\Rules\EachElement;
use haddowg\JsonApiLaravel\Validation\Rules\GreaterThan;
use haddowg\JsonApiLaravel\Validation\Rules\LessThan;
use haddowg\JsonApiLaravel\Validation\Rules\UuidVersion;
use haddowg\JsonApiLaravel\Validation\Rules\WhenRule;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Validation\Rules\In as InRule;
use Illuminate\Validation\Rules\NotIn as NotInRule;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Each core constraint value object maps to the `illuminate/validation` rule(s) that
 * enforce it, and the produced rules actually have teeth (a bad value fails with a
 * non-empty, localizable message; a good value passes). The composition and
 * closure-carrying constraints map to the shipped invokable rules; a constraint outside
 * the built-in vocabulary is delegated to the class-keyed extension point, and — absent a
 * translator — fails loud.
 *
 * @internal
 */
#[CoversClass(ConstraintTranslator::class)]
final class ConstraintTranslatorTest extends Orchestra
{
    private ConstraintTranslator $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->translator = new ConstraintTranslator();
    }

    #[Test]
    public function itTranslatesTheNumericBounds(): void
    {
        self::assertEquals(['numeric', 'min:5', new BlankString(new Min(5))], $this->translator->translate(new Min(5)));
        self::assertSame(['numeric', 'max:5'], $this->translator->translate(new Max(5)));
        self::assertEquals(['numeric', 'multiple_of:3', new BlankString(new MultipleOf(3))], $this->translator->translate(new MultipleOf(3)));

        self::assertTrue($this->fails($this->translator->translate(new Min(5)), 4));
        self::assertFalse($this->fails($this->translator->translate(new Min(5)), 5));
        self::assertTrue($this->fails($this->translator->translate(new MultipleOf(3)), 4));
    }

    #[Test]
    public function itShipsTheExclusiveNumericBoundsAsInvokableRules(): void
    {
        $min = $this->translator->translate(new ExclusiveMin(5));
        $max = $this->translator->translate(new ExclusiveMax(5));

        self::assertInstanceOf(GreaterThan::class, $min[0]);
        self::assertInstanceOf(LessThan::class, $max[0]);

        // Exclusive: the bound itself fails.
        self::assertTrue($this->fails($min, 5));
        self::assertFalse($this->fails($min, 6));
        self::assertTrue($this->fails($max, 5));
        self::assertFalse($this->fails($max, 4));
    }

    #[Test]
    public function itTranslatesTheStringLengthBoundsWithAStringInterpretation(): void
    {
        self::assertEquals(['string', 'min:3', new BlankString(new MinLength(3))], $this->translator->translate(new MinLength(3)));
        self::assertEquals(['string', 'max:3', new BlankString(new MaxLength(3))], $this->translator->translate(new MaxLength(3)));

        self::assertTrue($this->fails($this->translator->translate(new MinLength(3)), 'ab'));
        self::assertFalse($this->fails($this->translator->translate(new MinLength(3)), 'abc'));
        // A numeric-looking string is measured by length, not value (no numeric rule).
        self::assertTrue($this->fails($this->translator->translate(new MinLength(3)), '12'));
    }

    #[Test]
    public function itTranslatesTheCollectionCounts(): void
    {
        self::assertEquals(['array', 'min:2', new BlankString(new MinItems(2))], $this->translator->translate(new MinItems(2)));
        self::assertEquals(['array', 'max:2', new BlankString(new MaxItems(2))], $this->translator->translate(new MaxItems(2)));
        self::assertEquals(['array', 'min:2', new BlankString(new MinProperties(2))], $this->translator->translate(new MinProperties(2)));
        self::assertEquals(['array', 'max:2', new BlankString(new MaxProperties(2))], $this->translator->translate(new MaxProperties(2)));

        self::assertTrue($this->fails($this->translator->translate(new MinItems(2)), ['a']));
        self::assertFalse($this->fails($this->translator->translate(new MinItems(2)), ['a', 'b']));
    }

    #[Test]
    public function itShipsUniqueItemsAsADistinctArrayRule(): void
    {
        $rules = $this->translator->translate(new UniqueItems());
        self::assertInstanceOf(DistinctArray::class, $rules[0]);

        self::assertTrue($this->fails($rules, ['a', 'a']));
        self::assertFalse($this->fails($rules, ['a', 'b']));
    }

    #[Test]
    public function itTranslatesTheStringFormats(): void
    {
        self::assertEquals(['email', new BlankString(new EmailFormat())], $this->translator->translate(new EmailFormat()));
        self::assertEquals(['email:strict', new BlankString(new EmailFormat(true))], $this->translator->translate(new EmailFormat(true)));
        self::assertEquals(['url', new BlankString(new UrlFormat())], $this->translator->translate(new UrlFormat()));
        self::assertEquals(['url:https', new BlankString(new UrlFormat(['https']))], $this->translator->translate(new UrlFormat(['https'])));
        self::assertEquals([new UuidVersion(), new BlankString(new UuidFormat())], $this->translator->translate(new UuidFormat()));
        self::assertEquals(['ulid', new BlankString(new UlidFormat())], $this->translator->translate(new UlidFormat()));
        self::assertEquals(['ipv4', new BlankString(new IpFormat(4))], $this->translator->translate(new IpFormat(4)));
        self::assertEquals(['ipv6', new BlankString(new IpFormat(6))], $this->translator->translate(new IpFormat(6)));
        self::assertEquals(['ip', new BlankString(new IpFormat())], $this->translator->translate(new IpFormat()));

        self::assertTrue($this->fails($this->translator->translate(new EmailFormat()), 'not-an-email'));
        self::assertFalse($this->fails($this->translator->translate(new EmailFormat()), 'a@b.com'));
    }

    #[Test]
    public function anyVersionUuidTakesOnlyVersionsOneToEightWithTheRfcVariant(): void
    {
        $rules = $this->translator->translate(new UuidFormat());

        self::assertFalse($this->fails($rules, '01938f3e-7b2c-7d4e-8f00-0123456789ab')); // v7
        self::assertFalse($this->fails($rules, '00000000-0000-1000-A000-000000000000')); // v1, upper-case variant
        self::assertTrue($this->fails($rules, '00000000-0000-0000-0000-000000000000')); // nil
        self::assertTrue($this->fails($rules, '00000000-0000-9000-8000-000000000000')); // no version 9
        self::assertTrue($this->fails($rules, '00000000-0000-4000-c000-000000000000')); // not the RFC variant
        self::assertTrue($this->fails($rules, 'not-a-uuid'));
        self::assertEquals($rules[0], $this->translator->translate(new UuidFormat(9))[0]);
    }

    #[Test]
    public function itShipsAVersionSpecificUuidAsAnInvokableRule(): void
    {
        $rules = $this->translator->translate(new UuidFormat(4));
        self::assertInstanceOf(UuidVersion::class, $rules[0]);

        self::assertTrue($this->fails($rules, '00000000-0000-1000-8000-000000000000')); // v1, not v4
        self::assertFalse($this->fails($rules, '00000000-0000-4000-8000-000000000000')); // v4
        self::assertFalse($this->fails($rules, '00000000-0000-4000-B000-000000000000')); // v4, upper-case variant
        self::assertTrue($this->fails($rules, '00000000-0000-4000-c000-000000000000')); // v4, not the RFC variant
        self::assertTrue($this->fails($rules, '00000000-0000-4000-0000-000000000000')); // v4, not the RFC variant
    }

    #[Test]
    public function itTranslatesPatternAndSlugToADelimitedRegexRule(): void
    {
        self::assertEquals(
            ['regex:~[a-z]+~Du', new BlankString(new Pattern('[a-z]+'))],
            $this->translator->translate(new Pattern('[a-z]+')),
        );
        self::assertEquals(
            ['regex:~^[a-z0-9]+(?:-[a-z0-9]+)*$~Du', new BlankString(new SlugFormat())],
            $this->translator->translate(new SlugFormat()),
        );

        self::assertTrue($this->fails($this->translator->translate(new Pattern('^[0-9]{5}$')), 'ABCDE'));
        self::assertFalse($this->fails($this->translator->translate(new Pattern('^[0-9]{5}$')), '12345'));
    }

    #[Test]
    public function aPatternAnchorRefusesATrailingNewline(): void
    {
        // ECMA-262's `$` matches only at the end of input; PCRE's also matches before a
        // final newline unless the pattern carries `D`.
        self::assertFalse($this->fails($this->translator->translate(new Pattern('^[a-z]+$')), 'abc'));
        self::assertTrue($this->fails($this->translator->translate(new Pattern('^[a-z]+$')), "abc\n"));
        self::assertTrue($this->fails($this->translator->translate(new SlugFormat()), "my-slug\n"));
        self::assertTrue($this->fails($this->translator->translate(new Pattern('^-?[0-9]+$')), "2024\n"));
    }

    #[Test]
    public function aPatternCountsCharactersNotBytes(): void
    {
        self::assertFalse($this->fails($this->translator->translate(new Pattern('^.{3}$')), 'été'));
        self::assertTrue($this->fails($this->translator->translate(new Pattern('^.{3}$')), 'étés'));
    }

    #[Test]
    public function aValueThatIsNotValidUtf8FailsAPattern(): void
    {
        self::assertTrue($this->fails($this->translator->translate(new Pattern('^.+$')), "\xFF"));
    }

    #[Test]
    public function aBlankStringCompanionAppliesTheSameAnchors(): void
    {
        // A whitespace-only value reaches the BlankString companion, not the regex rule.
        self::assertFalse($this->fails($this->translator->translate(new Pattern('^ +$')), '  '));
        self::assertTrue($this->fails($this->translator->translate(new Pattern('^ +$')), "  \n"));
    }

    #[Test]
    public function itTranslatesTheEnumMembershipsToRuleObjects(): void
    {
        $in = $this->translator->translate(new In(['a', 'b']));
        $notIn = $this->translator->translate(new NotIn(['a']));

        self::assertInstanceOf(InRule::class, $in[0]);
        self::assertInstanceOf(NotInRule::class, $notIn[0]);

        self::assertTrue($this->fails($in, 'c'));
        self::assertFalse($this->fails($in, 'a'));
        self::assertTrue($this->fails($notIn, 'a'));
        self::assertFalse($this->fails($notIn, 'b'));
    }

    #[Test]
    public function itShipsEachAsAnArrayElementRule(): void
    {
        $rules = $this->translator->translate(new Each([new MinLength(3)]));
        self::assertInstanceOf(EachElement::class, $rules[0]);

        self::assertTrue($this->fails($rules, ['abc', 'ab']));
        self::assertFalse($this->fails($rules, ['abc', 'defg']));
        // The violation is keyed by the failing element.
        self::assertSame(['value.1'], $this->errorKeys($rules, ['abc', 'ab']));
    }

    #[Test]
    public function itTranslatesSequentiallyToABailLedRuleSet(): void
    {
        self::assertEquals(
            ['bail', 'string', 'min:3', new BlankString(new MinLength(3))],
            $this->translator->translate(new Sequentially([new MinLength(3)])),
        );
    }

    #[Test]
    public function itShipsAtLeastOneOfAsAnOrCombinatorRule(): void
    {
        $rules = $this->translator->translate(new AtLeastOneOf([new MinLength(10), new In(['ok'])]));
        self::assertInstanceOf(AtLeastOneOfRule::class, $rules[0]);

        // Passes the second alternative (In), fails the first (length) — one is enough.
        self::assertFalse($this->fails($rules, 'ok'));
        // Fails both alternatives.
        self::assertTrue($this->fails($rules, 'no'));
    }

    #[Test]
    public function itShipsWhenAsAConditionalRule(): void
    {
        $when = new When(
            static fn(mixed $value): bool => \is_string($value) && \str_starts_with($value, 'PROMO-'),
            [new MinLength(12)],
        );
        $rules = $this->translator->translate($when);
        self::assertInstanceOf(WhenRule::class, $rules[0]);

        self::assertTrue($this->fails($rules, 'PROMO-X'));   // condition holds → length checked
        self::assertFalse($this->fails($rules, 'FREE'));     // condition fails → skipped
    }

    #[Test]
    public function itShipsTheClosureDateBoundsAsInvokableRules(): void
    {
        $after = $this->translator->translate(new After(new \DateTimeImmutable('2020-01-01T00:00:00+00:00')));
        $before = $this->translator->translate(new Before(new \DateTimeImmutable('2020-01-01T00:00:00+00:00')));
        $between = $this->translator->translate(new Between(
            new \DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new \DateTimeImmutable('2020-12-31T00:00:00+00:00'),
        ));

        self::assertInstanceOf(AfterDate::class, $after[0]);
        self::assertInstanceOf(BeforeDate::class, $before[0]);
        self::assertInstanceOf(BetweenDates::class, $between[0]);

        self::assertTrue($this->fails($after, '2019-01-01T00:00:00+00:00'));
        self::assertFalse($this->fails($after, '2021-01-01T00:00:00+00:00'));
        self::assertTrue($this->fails($before, '2021-01-01T00:00:00+00:00'));
        self::assertTrue($this->fails($between, '2021-06-01T00:00:00+00:00'));
        self::assertFalse($this->fails($between, '2020-06-01T00:00:00+00:00'));
    }

    #[Test]
    public function itPassesLaravelRulesThroughUntranslated(): void
    {
        $invokable = new GreaterThan(3);

        // The carrier holds ready-made illuminate/validation rules — the translator returns
        // them verbatim, no class-keyed extension translator needed.
        self::assertSame(['min:3', $invokable], $this->translator->translate(LaravelRules::make(['min:3', $invokable])));
    }

    #[Test]
    public function aLaravelRuleActuallyValidatesThroughTheSamePass(): void
    {
        $rules = $this->translator->translate(LaravelRules::make(['string', 'min:3']));

        self::assertTrue($this->fails($rules, 'ab'));   // too short → fails
        self::assertFalse($this->fails($rules, 'abc')); // long enough → ok
    }

    #[Test]
    public function laravelRulesAreSchemaInvisibleUntilAuthorDeclaresOne(): void
    {
        // A native rule validates but contributes nothing to the projected schema…
        self::assertSame([], LaravelRules::make(['min:3'])->contribute(Schema::create())->toArray());

        // …until the author declares the neutral value schema it implies.
        $documented = LaravelRules::make(['min:3'])
            ->schema(static fn(Schema $s): Schema => $s->withMinLength(3));
        self::assertSame(['minLength' => 3], $documented->contribute(Schema::create())->toArray());
    }

    #[Test]
    public function laravelRulesScopeToAWriteContext(): void
    {
        $onCreate = LaravelRules::make(['min:3'])->onCreate();

        self::assertTrue($onCreate->context()->onCreate);
        self::assertFalse($onCreate->context()->onUpdate);
    }

    #[Test]
    public function itDelegatesAnUnknownConstraintToARegisteredExtensionTranslator(): void
    {
        $custom = new class implements ConstraintInterface {
            public function context(): \haddowg\JsonApi\Resource\Constraint\Context
            {
                return new \haddowg\JsonApi\Resource\Constraint\Context();
            }
        };

        $extension = new class implements ConstraintTranslatorInterface {
            public function supports(ConstraintInterface $constraint): bool
            {
                return true;
            }

            public function translate(ConstraintInterface $constraint): array
            {
                return ['in:red,green'];
            }
        };

        $translator = new ConstraintTranslator([$extension]);
        self::assertSame(['in:red,green'], $translator->translate($custom));
    }

    #[Test]
    public function itFailsLoudForAnUntranslatableConstraint(): void
    {
        $custom = new class implements ConstraintInterface {
            public function context(): \haddowg\JsonApi\Resource\Constraint\Context
            {
                return new \haddowg\JsonApi\Resource\Constraint\Context();
            }
        };

        $this->expectException(\LogicException::class);
        $this->translator->translate($custom);
    }

    /**
     * Whether validating `$value` against the translated `$rules` fails, with a non-empty
     * message on failure (proving the rule has teeth and carries a detail).
     *
     * @param list<mixed> $rules
     */
    private function fails(array $rules, mixed $value): bool
    {
        $app = $this->app;
        \assert($app !== null);
        /** @var ValidationFactory $factory */
        $factory = $app->make(ValidationFactory::class);
        $validator = $factory->make(['value' => $value], ['value' => $rules]);

        if (!$validator->fails()) {
            return false;
        }

        self::assertNotSame('', $validator->errors()->first(), 'a failing rule carries a message');

        return true;
    }

    /**
     * The error keys validating `$value` against the translated `$rules` produces.
     *
     * @param list<mixed> $rules
     *
     * @return list<string>
     */
    private function errorKeys(array $rules, mixed $value): array
    {
        $app = $this->app;
        \assert($app !== null);
        /** @var ValidationFactory $factory */
        $factory = $app->make(ValidationFactory::class);

        return \array_values(\array_map('strval', $factory->make(['value' => $value], ['value' => $rules])->errors()->keys()));
    }
}
