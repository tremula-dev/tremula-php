<?php

declare(strict_types=1);

namespace Tremula\Tests;

use PHPUnit\Framework\TestCase;
use Tremula\Attribute\TremulaArray;
use Tremula\Attribute\TremulaField;
use Tremula\Bytes;
use Tremula\Cbor;
use Tremula\Tests\Fixtures\CartItem;
use Tremula\Tests\Fixtures\Session;
use Tremula\Tests\Fixtures\SessionStatus;
use Tremula\TremulaMapper;
use Tremula\TremulaSet;

enum PriorityLevel: int
{
    case Low = 1;
    case Medium = 2;
    case High = 3;
}

enum ColorUnit
{
    case Red;
    case Green;
    case Blue;
}

final readonly class AddressDto
{
    public function __construct(
        public string $city,
        #[TremulaField(name: 'postal_code')]
        public string $postalCode,
    ) {
    }
}

final readonly class ProfileDto
{
    /**
     * @param list<CartItem> $items
     */
    public function __construct(
        public string $name,
        public AddressDto $address,
        public PriorityLevel $priority,
        public ColorUnit $color,
        #[TremulaArray(CartItem::class)]
        public array $items,
        #[TremulaArray(SessionStatus::class)]
        public TremulaSet $allowedStatuses,
        public Bytes $avatar,
        public \DateTimeImmutable $joinedAt,
        public ?string $nickname = null,
        public bool $verified = true,
        #[TremulaField(ignore: true)]
        public string $secret = 'not-serialized',
    ) {
    }
}

final class MutableUserDto
{
    public string $name;

    #[TremulaField(name: 'age_years')]
    public int $age = 0;

    public float $balance = 0.0;

    public bool $active = false;

    public ?string $email = null;

    public ?AddressDto $address = null;

    /** @var list<CartItem> */
    #[TremulaArray(CartItem::class)]
    public array $favorites = [];

    #[TremulaField(ignore: true)]
    public string $transient = 'local';
}

final readonly class CoercionDto
{
    public function __construct(
        public int $count,
        public float $ratio,
        public bool $enabled,
        public string $label,
        public int|string $flexible,
        public ?string $optionalNoDefault,
        public ?string $optionalWithDefault = 'fallback',
    ) {
    }
}

final readonly class ComputedReadonlyDto
{
    public string $upper;

    public function __construct(
        public string $raw,
    ) {
        $this->upper = strtoupper($raw);
    }
}

final class CyclicNode
{
    public string $id;
    public ?CyclicNode $next = null;

    public function __construct(string $id)
    {
        $this->id = $id;
    }
}

abstract class AbstractSampleDto
{
    public string $id = 'x';
}

final readonly class IgnoredRequiredParamDto
{
    public function __construct(
        #[TremulaField(ignore: true)]
        public string $impossible,
    ) {
    }
}

final class TremulaMapperTest extends TestCase
{
    public function testReadonlyDtoRoundTripAndCborCompatibility(): void
    {
        $joined = new \DateTimeImmutable('2026-06-15T12:30:45.123456Z', new \DateTimeZone('UTC'));
        $avatar = new Bytes("\x89PNG\r\n\x1a\n");

        $profile = new ProfileDto(
            name: 'Ada Lovelace',
            address: new AddressDto(city: 'London', postalCode: 'SW1A 1AA'),
            priority: PriorityLevel::High,
            color: ColorUnit::Blue,
            items: [
                new CartItem(sku: 'A1', qty: 2, unitPrice: 19.99),
                new CartItem(sku: 'B2', qty: 1, unitPrice: 5.0),
            ],
            allowedStatuses: new TremulaSet([SessionStatus::Active, SessionStatus::Idle]),
            avatar: $avatar,
            joinedAt: $joined,
            nickname: null,
            verified: true,
            secret: 'should-be-ignored',
        );

        $wire = TremulaMapper::toValue($profile);
        self::assertIsArray($wire);
        self::assertArrayNotHasKey('secret', $wire);
        self::assertSame('Ada Lovelace', $wire['name']);
        self::assertSame(['city' => 'London', 'postal_code' => 'SW1A 1AA'], $wire['address']);
        self::assertSame(3, $wire['priority']);
        self::assertSame('Blue', $wire['color']);
        self::assertSame([
            ['sku' => 'A1', 'qty' => 2, 'unit_price' => 19.99],
            ['sku' => 'B2', 'qty' => 1, 'unit_price' => 5.0],
        ], $wire['items']);
        self::assertInstanceOf(TremulaSet::class, $wire['allowedStatuses']);
        self::assertSame(['active', 'idle'], $wire['allowedStatuses']->toArray());
        self::assertInstanceOf(Bytes::class, $wire['avatar']);
        self::assertTrue($avatar->equals($wire['avatar']));
        self::assertInstanceOf(\DateTimeImmutable::class, $wire['joinedAt']);

        // Full CBOR wire round-trip
        $decoded = Cbor::decode(Cbor::encode($wire));
        $hydrated = TremulaMapper::fromValue($decoded, ProfileDto::class);

        self::assertInstanceOf(ProfileDto::class, $hydrated);
        self::assertSame('Ada Lovelace', $hydrated->name);
        self::assertSame('London', $hydrated->address->city);
        self::assertSame('SW1A 1AA', $hydrated->address->postalCode);
        self::assertSame(PriorityLevel::High, $hydrated->priority);
        self::assertSame(ColorUnit::Blue, $hydrated->color);
        self::assertCount(2, $hydrated->items);
        self::assertInstanceOf(CartItem::class, $hydrated->items[0]);
        self::assertSame('A1', $hydrated->items[0]->sku);
        self::assertSame(2, $hydrated->items[0]->qty);
        self::assertEqualsWithDelta(19.99, $hydrated->items[0]->unitPrice, 1e-9);
        self::assertInstanceOf(CartItem::class, $hydrated->items[1]);
        self::assertSame('B2', $hydrated->items[1]->sku);

        self::assertInstanceOf(TremulaSet::class, $hydrated->allowedStatuses);
        self::assertCount(2, $hydrated->allowedStatuses);
        self::assertTrue($hydrated->allowedStatuses->contains(SessionStatus::Active));
        self::assertTrue($hydrated->allowedStatuses->contains(SessionStatus::Idle));

        self::assertTrue($avatar->equals($hydrated->avatar));
        self::assertSame('2026-06-15T12:30:45.123456+00:00', $hydrated->joinedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertNull($hydrated->nickname);
        self::assertTrue($hydrated->verified);
        // Ignored property gets its constructor default
        self::assertSame('not-serialized', $hydrated->secret);
    }

    public function testMutableDtoHydrationAndSerialization(): void
    {
        $user = new MutableUserDto();
        $user->name = 'Grace Hopper';
        $user->age = 85;
        $user->balance = 120.5;
        $user->active = true;
        $user->email = 'grace@navy.mil';
        $user->address = new AddressDto('Arlington', '22201');
        $user->favorites = [new CartItem('COBOL-1', 1, 42.0)];
        $user->transient = 'custom-local';

        $wire = TremulaMapper::toValue($user);
        self::assertIsArray($wire);
        self::assertArrayNotHasKey('transient', $wire);
        self::assertSame(85, $wire['age_years']);
        self::assertArrayNotHasKey('age', $wire);

        $hydrated = TremulaMapper::fromValue($wire, MutableUserDto::class);
        self::assertInstanceOf(MutableUserDto::class, $hydrated);
        self::assertSame('Grace Hopper', $hydrated->name);
        self::assertSame(85, $hydrated->age);
        self::assertEqualsWithDelta(120.5, $hydrated->balance, 1e-9);
        self::assertTrue($hydrated->active);
        self::assertSame('grace@navy.mil', $hydrated->email);
        self::assertInstanceOf(AddressDto::class, $hydrated->address);
        self::assertSame('Arlington', $hydrated->address->city);
        self::assertCount(1, $hydrated->favorites);
        self::assertInstanceOf(CartItem::class, $hydrated->favorites[0]);
        self::assertSame('COBOL-1', $hydrated->favorites[0]->sku);
        self::assertSame('local', $hydrated->transient);

        // Partial map respects defaults and ignores extra unknown keys
        $minimal = TremulaMapper::fromValue(['name' => 'Alan', 'unknown_field' => 123], MutableUserDto::class);
        self::assertSame('Alan', $minimal->name);
        self::assertSame(0, $minimal->age);
        self::assertSame(0.0, $minimal->balance);
        self::assertFalse($minimal->active);
        self::assertNull($minimal->email);
        self::assertNull($minimal->address);
        self::assertSame([], $minimal->favorites);
    }

    public function testScalarCoercionNullableAndDefaultProperties(): void
    {
        $dto = TremulaMapper::fromValue([
            'count' => '42',
            'ratio' => 7,
            'enabled' => 1,
            'label' => 99,
            'flexible' => 'text-value',
        ], CoercionDto::class);

        self::assertSame(42, $dto->count);
        self::assertSame(7.0, $dto->ratio);
        self::assertTrue($dto->enabled);
        self::assertSame('99', $dto->label);
        self::assertSame('text-value', $dto->flexible);
        self::assertNull($dto->optionalNoDefault);
        self::assertSame('fallback', $dto->optionalWithDefault);

        // Explicit null overrides default on nullable parameter; exact float->int and int in union
        $dto2 = TremulaMapper::fromValue([
            'count' => 10.0,
            'ratio' => '3.25',
            'enabled' => 'false',
            'label' => 'ok',
            'flexible' => 123,
            'optionalWithDefault' => null,
        ], CoercionDto::class);

        self::assertSame(10, $dto2->count);
        self::assertEqualsWithDelta(3.25, $dto2->ratio, 1e-9);
        self::assertFalse($dto2->enabled);
        self::assertSame(123, $dto2->flexible);
        self::assertNull($dto2->optionalWithDefault);
    }

    public function testDateTimeMutableToImmutableAndEpochHydration(): void
    {
        $mutableDt = new \DateTime('2026-01-02T03:04:05+02:00');
        $mapped = TremulaMapper::toValue($mutableDt);
        self::assertInstanceOf(\DateTimeImmutable::class, $mapped);
        self::assertSame($mutableDt->getTimestamp(), $mapped->getTimestamp());

        $fromIso = TremulaMapper::fromValue('2026-01-02T03:04:05Z', \DateTimeImmutable::class);
        self::assertSame('2026-01-02T03:04:05+00:00', $fromIso->format(\DateTimeInterface::ATOM));

        $fromEpochInt = TremulaMapper::fromValue(1767323045, \DateTimeImmutable::class);
        self::assertSame('2026-01-02T03:04:05+00:00', $fromEpochInt->format(\DateTimeInterface::ATOM));

        $fromEpochFloat = TremulaMapper::fromValue(1767323045.5, \DateTimeImmutable::class);
        self::assertSame('2026-01-02T03:04:05.500000', $fromEpochFloat->format('Y-m-d\TH:i:s.u'));
    }

    public function testDirectValueTypesAndComputedReadonlyProperty(): void
    {
        self::assertSame(SessionStatus::Idle, TremulaMapper::fromValue('idle', SessionStatus::class));
        self::assertSame(PriorityLevel::Medium, TremulaMapper::fromValue(2, PriorityLevel::class));
        self::assertSame(ColorUnit::Green, TremulaMapper::fromValue('Green', ColorUnit::class));

        $bytes = TremulaMapper::fromValue("\x01\x02", Bytes::class);
        self::assertTrue((new Bytes("\x01\x02"))->equals($bytes));

        $set = TremulaMapper::fromValue(['a', 'b', 'a'], TremulaSet::class);
        self::assertSame(['a', 'b'], $set->toArray());

        // Readonly class with constructor-computed non-promoted property does not crash on re-hydration
        $computed = new ComputedReadonlyDto('hello');
        $wire = TremulaMapper::toValue($computed);
        self::assertSame(['upper' => 'HELLO', 'raw' => 'hello'], $wire);
        $back = TremulaMapper::fromValue($wire, ComputedReadonlyDto::class);
        self::assertSame('hello', $back->raw);
        self::assertSame('HELLO', $back->upper);

        // Session with defaults from minimal wire payload
        $session = TremulaMapper::fromValue(['user_id' => 'u-99'], Session::class);
        self::assertSame('u-99', $session->userId);
        self::assertSame(0, $session->views);
        self::assertSame(SessionStatus::Active, $session->status);
        self::assertSame([], $session->cart);
        self::assertNull($session->tags);
        self::assertNull($session->token);
        self::assertNull($session->createdAt);
        self::assertSame('ephemeral', $session->localOnly);
    }

    public function testErrorOnMissingRequiredConstructorField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required field 'user_id'");
        TremulaMapper::fromValue(['views' => 5], Session::class);
    }

    public function testErrorOnMissingRequiredMutableProperty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Missing required field 'name'");
        TremulaMapper::fromValue(['age_years' => 20], MutableUserDto::class);
    }

    public function testErrorOnNullForNonNullableField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not allow null');
        TremulaMapper::fromValue(['user_id' => null], Session::class);
    }

    public function testErrorOnInvalidBackedEnumValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value');
        TremulaMapper::fromValue(['user_id' => 'u1', 'status' => 'deleted'], Session::class);
    }

    public function testErrorOnInvalidScalarCoercion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected int');
        TremulaMapper::fromValue(['user_id' => 'u1', 'views' => 'not-a-number'], Session::class);
    }

    public function testErrorOnNonMapInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TremulaMapper::fromValue('not-an-array', Session::class);
    }

    public function testErrorOnListInputForDto(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TremulaMapper::fromValue(['a', 'b'], Session::class);
    }

    public function testErrorOnNonExistentClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        /** @phpstan-ignore-next-line */
        TremulaMapper::fromValue([], 'Tremula\\Tests\\DoesNotExistDto');
    }

    public function testErrorOnAbstractClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TremulaMapper::fromValue(['id' => '1'], AbstractSampleDto::class);
    }

    public function testErrorOnIgnoredRequiredParameterWithoutDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TremulaMapper::fromValue([], IgnoredRequiredParamDto::class);
    }

    public function testErrorOnCircularReference(): void
    {
        $a = new CyclicNode('a');
        $b = new CyclicNode('b');
        $a->next = $b;
        $b->next = $a;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular object reference');
        TremulaMapper::toValue($a);
    }

    public function testErrorOnClosureSerialization(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TremulaMapper::toValue(static fn (): int => 1);
    }
}
