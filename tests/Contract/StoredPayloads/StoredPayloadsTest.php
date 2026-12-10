<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\StoredPayloads;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Billing\Infra\Shared\AggregateRootNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\File;
use Psl\Filesystem;
use Psl\Iter;
use Psl\Json;
use Psl\Str;
use Psl\Type;
use Psl\Vec;

/**
 * Reads back messages exactly as an event store holds them today.
 *
 * Every other serialization test encodes an event and decodes it with the same code, so renaming a
 * payload key, an event name or an id type on both sides still passes. These fixtures were written
 * once and never change: `tools/check-stored-payload-fixtures.php` fails any pull request that edits,
 * renames or deletes one. A rename therefore breaks a fixture here, which is the point.
 *
 * Each `{event name}.json` holds one message (headers and payload) as the current code stores it,
 * and must read back and store again as the same message. A `{event name}@{variant}.json` holds an
 * older shape of the same event, such as one written before an optional key existed, and must still
 * decode to that event.
 *
 * To add an event, add its fixture: serialize a message with `BillingClassNames::inflector()` and
 * `ConstructingMessageSerializer`, then write the JSON here. Never edit an existing one.
 */
#[CoversNothing]
final class StoredPayloadsTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/Fixtures/';

    private const string VARIANT_SEPARATOR = '@';

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function currentFixtures(): iterable
    {
        foreach (self::fixtures() as $fixture) {
            if (self::isVariant($fixture)) {
                continue;
            }

            yield $fixture => [$fixture];
        }
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function olderFixtures(): iterable
    {
        foreach (self::fixtures() as $fixture) {
            if (!self::isVariant($fixture)) {
                continue;
            }

            yield $fixture => [$fixture];
        }
    }

    /**
     * @param non-empty-string $fixture
     */
    #[Test]
    #[DataProvider('currentFixtures')]
    public function aStoredMessageReadsBackAndStoresAgainUnchanged(string $fixture): void
    {
        $stored = self::read($fixture);
        $serializer = self::serializer();

        $message = $serializer->unserializePayload($stored);

        self::assertSame(self::classNamed(self::eventName($fixture)), $message->payload()::class);
        self::assertInstanceOf(
            self::classNamed(Type\string()->coerce($stored['headers'][Header::AGGREGATE_ROOT_ID_TYPE] ?? null)),
            $message->aggregateRootId(),
        );
        self::assertContains(
            Type\string()->coerce($stored['headers'][Header::AGGREGATE_ROOT_TYPE] ?? null),
            AggregateRootNames::MAP,
        );

        $storedAgain = Json\typed(Json\encode($serializer->serializeMessage($message)), self::rowType());

        self::assertSame(self::sorted($stored), self::sorted($storedAgain));
    }

    /**
     * @param non-empty-string $fixture
     */
    #[Test]
    #[DataProvider('olderFixtures')]
    public function anOlderStoredShapeStillDecodes(string $fixture): void
    {
        $message = self::serializer()->unserializePayload(self::read($fixture));

        self::assertSame(self::classNamed(self::eventName($fixture)), $message->payload()::class);
    }

    #[Test]
    public function everyStoredEventNameHasAFixture(): void
    {
        $covered = Vec\map(
            Vec\filter(self::fixtures(), static fn(string $fixture): bool => !self::isVariant($fixture)),
            self::eventName(...),
        );

        self::assertSame(
            [],
            Vec\values(Vec\filter(
                self::storedEventNames(),
                static fn(string $name): bool => !Iter\contains($covered, $name),
            )),
            'These stored event names have no fixture in ' . self::FIXTURES,
        );
    }

    #[Test]
    public function everyFixtureNamesAStoredEvent(): void
    {
        self::assertSame(
            [],
            Vec\values(Vec\filter(
                self::fixtures(),
                static fn(string $fixture): bool => !Iter\contains(self::storedEventNames(), self::eventName($fixture)),
            )),
            'These fixtures name no event in any {Context}EventNames::MAP.',
        );
    }

    /**
     * Every stored name that is neither an id type nor an aggregate type is an event name.
     *
     * @return list<non-empty-string>
     */
    private static function storedEventNames(): array
    {
        return Vec\values(Vec\filter(
            BillingClassNames::map(),
            static fn(string $name): bool => (
                !Iter\contains(IdentifierNames::MAP, $name) && !Iter\contains(AggregateRootNames::MAP, $name)
            ),
        ));
    }

    /**
     * @return list<non-empty-string> the fixture file names, sorted
     */
    private static function fixtures(): array
    {
        return Vec\sort(Vec\map(
            Filesystem\read_directory(self::FIXTURES),
            static fn(string $path): string => Type\non_empty_string()->coerce(Filesystem\get_basename(Type\non_empty_string()->coerce(
                $path,
            ))),
        ));
    }

    private static function isVariant(string $fixture): bool
    {
        return Str\contains($fixture, self::VARIANT_SEPARATOR);
    }

    private static function eventName(string $fixture): string
    {
        return Str\before($fixture, self::VARIANT_SEPARATOR) ?? Str\strip_suffix($fixture, '.json');
    }

    /**
     * @return class-string
     */
    private static function classNamed(string $name): string
    {
        $class = Dict\flip(BillingClassNames::map())[$name] ?? null;

        self::assertNotNull($class, "No stored class is named {$name}.");

        return $class;
    }

    private static function serializer(): ConstructingMessageSerializer
    {
        return new ConstructingMessageSerializer(BillingClassNames::inflector());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function read(string $fixture): array
    {
        return Json\typed(File\read(self::FIXTURES . $fixture), self::rowType());
    }

    /**
     * @return Type\TypeInterface<array<string, array<string, mixed>>>
     */
    private static function rowType(): Type\TypeInterface
    {
        return Type\shape([
            'headers' => Type\dict(Type\string(), Type\mixed()),
            'payload' => Type\dict(Type\string(), Type\mixed()),
        ]);
    }

    /**
     * Key order is not part of what a store holds, so it is not compared.
     */
    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        $sorted = Dict\map($value, self::sorted(...));

        return \array_is_list($sorted) ? $sorted : Dict\sort_by_key($sorted);
    }
}
