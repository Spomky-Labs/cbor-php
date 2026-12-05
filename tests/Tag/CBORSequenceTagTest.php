<?php

declare(strict_types=1);

namespace CBOR\Test\Tag;

use function array_map;
use function array_unique;
use function bin2hex;
use CBOR\CBORObject;
use CBOR\Decoder;
use CBOR\DecoderInterface;
use CBOR\IndefiniteLengthByteStringObject;
use CBOR\Stream;
use CBOR\StringStream;
use CBOR\Tag\CBORSequenceTag;
use CBOR\Tag\GenericTag;
use CBOR\Tag\TagManager;
use CBOR\Tag\TimestampTag;
use CBOR\Test\CBORTestCase;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use function hex2bin;
use InvalidArgumentException;
use function pack;
use PHPUnit\Framework\Attributes\Test;
use function spl_object_id;
use function str_repeat;

/**
 * Tag 63, an encoded CBOR sequence (RFC 8742), and the items getSequence() reads from it.
 *
 * @internal
 */
final class CBORSequenceTagTest extends CBORTestCase
{
    #[Test]
    public function theItemsOfASequenceAreReturnedInOrder(): void
    {
        // 63(h'01 6161 a10102 f97e00 5f41014102ff c11a514b67b0 80'): 1, "a", {1: 2}, NaN, (_ h'01', h'02'),
        // 1(1363896240), []
        $tag = $this->decodeTag('d83f56016161a10102f97e005f41014102ffc11a514b67b080');

        $items = $tag->getSequence();

        static::assertSame(
            ['01', '6161', 'a10102', 'f97e00', '5f41014102ff', 'c11a514b67b0', '80'],
            array_map(static fn (CBORObject $item): string => bin2hex((string) $item), $items)
        );
        static::assertInstanceOf(UnsignedIntegerObject::class, $items[0]);
        static::assertInstanceOf(IndefiniteLengthByteStringObject::class, $items[4]);
        static::assertInstanceOf(TimestampTag::class, $items[5]);
    }

    #[Test]
    public function anEmptySequenceHasNoItems(): void
    {
        // 63(h'')
        static::assertSame([], $this->decodeTag('d83f40')->getSequence());
    }

    /**
     * The chunks of an indefinite length byte string are one sequence: an item may start in one and end in the next.
     */
    #[Test]
    public function aSequenceInAnIndefiniteLengthByteStringIsReadAcrossItsChunks(): void
    {
        // 63((_ h'0161', h'61')): 1, "a"
        $items = $this->decodeTag('d83f5f4201614161ff')->getSequence();

        static::assertSame(['01', '6161'], array_map(static fn (CBORObject $item): string => bin2hex((string) $item), $items));
    }

    #[Test]
    public function aSequenceWhoseLastItemIsCutShortIsRejected(): void
    {
        // 63(h'0162'): 1, then a text string of two bytes with none left
        $tag = $this->decodeTag('d83f420162');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Out of range. Expected: 2, read: 0.');
        $tag->getSequence();
    }

    #[Test]
    public function theItemsAreDecodedWithTheDecoderGiven(): void
    {
        // 63(h'c11a514b67b0'): 1(1363896240)
        $tag = $this->decodeTag('d83f46c11a514b67b0');

        $items = $tag->getSequence(Decoder::create(TagManager::create()));

        static::assertCount(1, $items);
        static::assertInstanceOf(GenericTag::class, $items[0]);
    }

    /**
     * Each item has to write back the very bytes it was read from, or the next one would start at the wrong place.
     */
    #[Test]
    public function anItemThatDoesNotWriteBackItsBytesIsRejected(): void
    {
        // 63(h'00'), read by a decoder that answers 1 whatever the bytes
        $tag = $this->decodeTag('d83f4100');
        $decoder = new class() implements DecoderInterface {
            public function decode(Stream $stream): CBORObject
            {
                return UnsignedIntegerObject::create(1);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid data. The sequence cannot be decoded.');
        $tag->getSequence($decoder);
    }

    #[Test]
    public function anItemLongerThanTheBytesLeftIsRejected(): void
    {
        // 63(h'00'), read by a decoder that answers "abc", four bytes, whatever the bytes
        $tag = $this->decodeTag('d83f4100');
        $decoder = new class() implements DecoderInterface {
            public function decode(Stream $stream): CBORObject
            {
                return TextStringObject::create('abc');
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid data. The sequence cannot be decoded.');
        $tag->getSequence($decoder);
    }

    /**
     * Every item used to be decoded from a stream of its own, over a copy of the bytes left after the previous one:
     * copying what remains at each item made the cost grow with the square of their number, and 400 000 one byte
     * items took six seconds. All of them are now read from one stream over the whole value.
     */
    #[Test]
    public function everyItemIsReadFromOneStream(): void
    {
        $items = 1000;
        // 63(h'0000...00'): 1000 times 0
        $tag = $this->decodeTag('d83f59' . bin2hex(pack('n', $items) . str_repeat("\x00", $items)));
        $decoder = new class() implements DecoderInterface {
            /**
             * @var Stream[] kept, so that no two of them can share an object id
             */
            public array $streams = [];

            private Decoder $decoder;

            public function __construct()
            {
                $this->decoder = Decoder::create();
            }

            public function decode(Stream $stream): CBORObject
            {
                $this->streams[] = $stream;

                return $this->decoder->decode($stream);
            }
        };

        $sequence = $tag->getSequence($decoder);

        static::assertCount($items, $sequence);
        static::assertCount($items, $decoder->streams);
        static::assertCount(1, array_unique(array_map(static fn (Stream $stream): int => spl_object_id($stream), $decoder->streams)));
    }

    private function decodeTag(string $hex): CBORSequenceTag
    {
        $object = $this->getDecoder()
            ->decode(StringStream::create((string) hex2bin($hex)));
        static::assertInstanceOf(CBORSequenceTag::class, $object);

        return $object;
    }
}
