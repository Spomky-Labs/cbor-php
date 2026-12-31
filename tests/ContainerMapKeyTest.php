<?php

declare(strict_types=1);

namespace CBOR\Test;

use function array_key_first;
use function bin2hex;
use CBOR\AbstractCBORObject;
use CBOR\ByteStringObject;
use CBOR\CBORObject;
use CBOR\IndefiniteLengthListObject;
use CBOR\IndefiniteLengthMapObject;
use CBOR\ListObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\StringStream;
use CBOR\Tag\Base64UrlEncodingTag;
use CBOR\Tag\GenericTag;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use function hex2bin;
use InvalidArgumentException;
use function iterator_to_array;
use function memory_get_usage;
use function pack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use function str_repeat;
use function strlen;

/**
 * What a list, a map or a tag costs when it is the key of a map.
 *
 * RFC 8949 section 3.1 allows any data item as a key, so a map can be the key of a map that is itself the key of
 * another one, down to the nesting limit of the decoder. Registering a key costs no more, in time and in memory, than
 * the bytes it adds to the document: what is below it was accounted for when the inner map was built.
 *
 * @internal
 */
final class ContainerMapKeyTest extends CBORTestCase
{
    private const LEVELS = 30;

    /**
     * @return iterable<string, array{callable(CBORObject): CBORObject}>
     */
    public static function waysToNestAKey(): iterable
    {
        $zero = UnsignedIntegerObject::create(0);

        yield 'a map' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()->add($key, $zero),
        ];
        yield 'a map built from its items' => [
            static fn (CBORObject $key): CBORObject => MapObject::create([MapItem::create($key, $zero)]),
        ];
        yield 'a map filled with the setter' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()->set(MapItem::create($key, $zero)),
        ];
        yield 'an indefinite length map' => [
            static fn (CBORObject $key): CBORObject => IndefiniteLengthMapObject::create()->add($key, $zero),
        ];
        yield 'a map in a list' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()->add(ListObject::create([$key]), $zero),
        ];
        yield 'a map in an indefinite length list' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()
                ->add(IndefiniteLengthListObject::create($key), $zero),
        ];
        yield 'a map in the value of a map' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()
                ->add(MapObject::create()->add($zero, $key), $zero),
        ];
        yield 'a map in the value of an indefinite length map' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()
                ->add(IndefiniteLengthMapObject::create()->add($zero, $key), $zero),
        ];
        yield 'a map in a tag' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()
                ->add(Base64UrlEncodingTag::create($key), $zero),
        ];
        yield 'a map in a tag, in a list, in a tag that normalizes' => [
            static fn (CBORObject $key): CBORObject => MapObject::create()->add(
                GenericTag::createFromLoadedData(24, "\xC8", ListObject::create([Base64UrlEncodingTag::create($key)])),
                $zero
            ),
        ];
    }

    /**
     * Counts instead of measuring a time: the innermost item is read once to register the key that holds it, however
     * many maps are built around that key.
     *
     * @param callable(CBORObject): CBORObject $nest
     */
    #[Test]
    #[DataProvider('waysToNestAKey')]
    public function anItemIsReadOnceHoweverManyKeysItIsNestedIn(callable $nest): void
    {
        $item = new class(CBORObject::MAJOR_TYPE_UNSIGNED_INTEGER, 7) extends AbstractCBORObject {
            public int $reads = 0;

            public function __toString(): string
            {
                ++$this->reads;

                return parent::__toString();
            }
        };

        $object = ListObject::create([$item]);
        for ($level = 0; $level < self::LEVELS; ++$level) {
            $object = $nest($object);
        }

        static::assertSame(1, $item->reads);
    }

    /**
     * @return iterable<string, array{CBORObject}>
     */
    public static function largeKeys(): iterable
    {
        $bytes = ByteStringObject::create(str_repeat('a', 10000));

        yield 'a list' => [ListObject::create([$bytes])];
        yield 'an indefinite length list' => [IndefiniteLengthListObject::create($bytes)];
        yield 'a map' => [MapObject::create()->add(UnsignedIntegerObject::create(1), $bytes)];
        yield 'an indefinite length map' => [
            IndefiniteLengthMapObject::create()->add(UnsignedIntegerObject::create(1), $bytes),
        ];
        yield 'a tag' => [Base64UrlEncodingTag::create($bytes)];
    }

    #[Test]
    #[DataProvider('largeKeys')]
    public function theOffsetOfAKeyDoesNotGrowWithTheKey(CBORObject $key): void
    {
        $value = UnsignedIntegerObject::create(0);
        $definite = iterator_to_array(MapObject::create()->add($key, $value));
        $indefinite = iterator_to_array(IndefiniteLengthMapObject::create()->add($key, $value));

        static::assertLessThan(100, strlen((string) array_key_first($definite)));
        static::assertLessThan(100, strlen((string) array_key_first($indefinite)));
    }

    /**
     * 990 maps, each one the key of the next, over 4 kB: 6 kB on the wire. The object tree takes less than two
     * megabytes; keeping the encoding of every key as well took more than sixteen.
     */
    #[Test]
    public function aKeyNestedDownToTheLimitIsDecodedWithinTheMemoryOfItsObjects(): void
    {
        $document = str_repeat("\xA1", 990) . "\x59" . pack('n', 4096) . str_repeat('a', 4096)
            . str_repeat("\x00", 990);
        // The classes are loaded, and the tags registered, before the measure starts.
        $decoder = $this->getDecoder();
        $decoder->decode(StringStream::create((string) hex2bin('a1a1810000d5a00000')));

        $before = memory_get_usage();
        $object = $decoder->decode(StringStream::create($document));
        $used = memory_get_usage() - $before;

        static::assertSame(bin2hex($document), bin2hex((string) $object));
        static::assertLessThan(3 * 1024 * 1024, $used);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keysThatDiffer(): iterable
    {
        yield 'lists: [0] and [1]' => ['8100', '8101'];
        yield 'lists: [0] and [_ 0]' => ['8100', '9f00ff'];
        yield 'lists: [[0], 1] and [[0, 1]]' => ['82810001', '81820001'];
        yield 'lists: 24 and 25 items' => ['9818' . str_repeat('00', 24), '9819' . str_repeat('00', 25)];
        yield 'maps: {0: 0} and {0: 1}' => ['a10000', 'a10001'];
        yield 'maps: {0: 0} and {_ 0: 0}' => ['a10000', 'bf0000ff'];
        yield 'maps: {0: 0, 1: 0} and {1: 0, 0: 0}' => ['a200000100', 'a201000000'];
        yield 'maps: 23 and 24 entries' => [self::mapOf(23), self::mapOf(24)];
        yield 'nested keys: {[0]: 0} and {[1]: 0}' => ['a1810000', 'a1810100'];
        yield 'nested keys: {[0]: 0} and {[0]: 1}' => ['a1810000', 'a1810001'];
        yield 'nested keys: {[0]: 0} and {_ [0]: 0}' => ['a1810000', 'bf810000ff'];
        yield 'nested keys: {{[0]: 0}: 0} and {{[1]: 0}: 0}' => ['a1a181000000', 'a1a181010000'];
        yield 'nested keys: {1.0: 0} and {true: 0}' => ['a1f93c0000', 'a1f500'];
        yield 'nested keys: {"a": 0} and {(_ "a"): 0}' => ['a1616100', 'a17f6161ff00'];
        yield 'nested keys: {2(h\'01\'): 0} and {2(h\'0001\'): 0}' => ['a1c2410100', 'a1c242000100'];
        yield 'nested keys: {1: 0, "1": 0} and {"1": 0, 1: 0}' => ['a20100613100', 'a26131000100'];
        yield 'tags: 21([0]) and 22([0])' => ['d58100', 'd68100'];
        yield 'tags: 21({[0]: 0}) and 21({[1]: 0})' => ['d5a1810000', 'd5a1810100'];
        yield 'a tag and its content: 21([0]) and [0]' => ['d58100', '8100'];
        yield 'a list and the byte string of its encoding' => ['8100', '428100'];
    }

    private static function mapOf(int $entries): string
    {
        $map = MapObject::create();
        for ($i = 0; $i < $entries; ++$i) {
            $map->add(UnsignedIntegerObject::create($i), UnsignedIntegerObject::create(0));
        }

        return bin2hex((string) $map);
    }

    #[Test]
    #[DataProvider('keysThatDiffer')]
    public function keysThatDifferAreBothKept(string $first, string $second): void
    {
        foreach (['a2' . $first . '00' . $second . '01', 'bf' . $second . '00' . $first . '01ff'] as $payload) {
            $object = $this->getDecoder()
                ->decode(StringStream::create((string) hex2bin($payload)))
            ;

            static::assertTrue($object instanceof MapObject || $object instanceof IndefiniteLengthMapObject);
            static::assertCount(2, $object);
            static::assertSame($payload, bin2hex((string) $object));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function containers(): iterable
    {
        yield 'a list' => ['8100'];
        yield 'an indefinite length list' => ['9f00ff'];
        yield 'a map' => ['a10000'];
        yield 'an indefinite length map' => ['bf0000ff'];
        yield 'a map with a list as a key' => ['a1810000'];
        yield 'an indefinite length map with a list as a key' => ['bf810000ff'];
        yield 'a map with a map with a list as a key as a key' => ['a1a181000000'];
        yield 'a map with two keys on one offset' => ['a20100613100'];
        yield 'a tag on a list' => ['d58100'];
        yield 'a tag on a map with a list as a key' => ['d5a1810000'];
    }

    #[Test]
    #[DataProvider('containers')]
    public function theSameContainerTwiceIsRejectedAndNamed(string $key): void
    {
        foreach (['a2' . $key . '00' . $key . '01', 'bf' . $key . '00' . $key . '01ff'] as $payload) {
            $message = null;
            try {
                $this->getDecoder()
                    ->decode(StringStream::create((string) hex2bin($payload)))
                ;
            } catch (InvalidArgumentException $exception) {
                $message = $exception->getMessage();
            }

            static::assertSame('Invalid key. The key "' . $key . '" is defined more than once in the map.', $message);
        }
    }

    #[Test]
    #[DataProvider('containers')]
    public function theValueOfAContainerKeyIsReplaced(string $key): void
    {
        $decoder = $this->getDecoder();
        $first = $decoder->decode(StringStream::create((string) hex2bin($key)));
        $second = $decoder->decode(StringStream::create((string) hex2bin($key)));

        $definite = MapObject::create()
            ->add($first, TextStringObject::create('A'))
            ->set(MapItem::create($second, TextStringObject::create('B')))
        ;
        $indefinite = IndefiniteLengthMapObject::create()
            ->add($first, TextStringObject::create('A'))
            ->set(MapItem::create($second, TextStringObject::create('B')))
        ;

        static::assertSame('a1' . $key . '6142', bin2hex((string) $definite));
        static::assertSame('bf' . $key . '6142ff', bin2hex((string) $indefinite));
    }
}
