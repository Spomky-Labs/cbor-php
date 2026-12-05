<?php

declare(strict_types=1);

namespace CBOR\Test;

use function array_fill;
use function array_merge;
use CBOR\Normalizable;
use CBOR\StringStream;
use CBOR\Tag\AbstractMultiDimensionalArrayTag;
use CBOR\Tag\ColumnMajorMultiDimensionalArrayTag;
use CBOR\Tag\RowMajorMultiDimensionalArrayTag;
use function chr;
use function count;
use InvalidArgumentException;
use function pack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use function range;
use function str_repeat;
use function strlen;

/**
 * What folding a multi-dimensional array (tags 40 and 1040) may cost.
 *
 * normalize() nests the flat values in one array per position of every dimension but the last. The product of the
 * dimensions has to equal the number of values, which bounds each level, but a dimension of size 1 adds a level of
 * one element arrays without changing that product: [n, 1, 1, ..., 1] with k ones folds n values into n * k arrays,
 * for a document of about n + k bytes. The number of dimensions is now bounded, and so is the number of arrays a
 * shape needs, relative to the number of values it folds.
 *
 * That bound only holds if each value costs the document something. The values have to be a plain array, a typed
 * array or a homogeneous array, as RFC 8746 requires: a multi-dimensional array used as the values of another one
 * hands it arrays already built, which it would wrap again, level after level.
 *
 * @internal
 */
final class MultiDimensionalArrayShapeTest extends CBORTestCase
{
    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function tagsAndValueKinds(): iterable
    {
        yield 'row-major, plain array of values' => [40, false];
        yield 'row-major, typed array of values' => [40, true];
        yield 'column-major, plain array of values' => [1040, false];
        yield 'column-major, typed array of values' => [1040, true];
    }

    /**
     * [4000, 1 x 63] stays within the bound on dimensions and folds 4 000 values into 252 001 arrays, from a document
     * of about four kilobytes. Without a bound on the dimensions either, [2000, 1 x 2000], four kilobytes too, took
     * 825 MB.
     */
    #[DataProvider('tagsAndValueKinds')]
    #[Test]
    public function aShapeThatNestsEachValueInManyArraysIsRejected(int $tag, bool $typedArray): void
    {
        $document = self::multiDimensionalArray(
            $tag,
            array_merge([4000], array_fill(0, 63, 1)),
            self::values(4000, $typedArray)
        );
        $object = $this->decode($document);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid dimensions. Folding 4000 values into this shape would build more than 8064 arrays.');
        $object->normalize();
    }

    /**
     * A map key that is not a list or a map is normalized while the map is decoded, so the same shape used as a key
     * cost as much inside decode() itself, with no normalize() call from the application.
     */
    #[DataProvider('tagsAndValueKinds')]
    #[Test]
    public function aMapKeyWithSuchAShapeIsRejectedWhileDecoding(int $tag, bool $typedArray): void
    {
        $key = self::multiDimensionalArray($tag, array_merge([4000], array_fill(0, 63, 1)), self::values(4000, $typedArray));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('would build more than 8064 arrays.');
        $this->getDecoder()
            ->decode(StringStream::create(self::head(5, 1) . $key . self::head(0, 0)));
    }

    /**
     * [4, 1, 1, 1] needs 1 + 4 + 4 + 4 = 13 arrays, one more than twice its 4 values plus its 4 dimensions.
     */
    #[Test]
    public function theFirstShapeOverTheArrayBudgetIsRejected(): void
    {
        $object = $this->decode(self::multiDimensionalArray(40, [4, 1, 1, 1], self::values(4, true)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid dimensions. Folding 4 values into this shape would build more than 12 arrays.');
        $object->normalize();
    }

    /**
     * [3, 1, 1, 1] needs 1 + 3 + 3 + 3 = 10 arrays, exactly twice its 3 values plus its 4 dimensions.
     */
    #[Test]
    public function theLastShapeWithinTheArrayBudgetIsFolded(): void
    {
        $object = $this->decode(self::multiDimensionalArray(40, [3, 1, 1, 1], self::uint8Array("\x01\x02\x03")));

        static::assertSame([[[[1]]], [[[2]]], [[[3]]]], $object->normalize());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function tooManyDimensions(): iterable
    {
        yield 'one over the bound' => [65];
        yield 'one hundred thousand' => [100000];
    }

    /**
     * [1, 1, ..., 1] keeps the product of the dimensions at 1, so a single value matched any number of them, and each
     * one added a level of nesting.
     */
    #[DataProvider('tooManyDimensions')]
    #[Test]
    public function aShapeWithTooManyDimensionsIsRejected(int $dimensions): void
    {
        $object = $this->decode(self::multiDimensionalArray(40, array_fill(0, $dimensions, 1), self::values(1, false)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid dimensions. A multi-dimensional array shall not have more than 64 dimensions.');
        $object->normalize();
    }

    #[Test]
    public function aShapeWithAsManyDimensionsAsTheBoundIsFolded(): void
    {
        $object = $this->decode(
            self::multiDimensionalArray(1040, array_fill(0, 64, 1), self::uint8Array("\x07"))
        );

        $value = $object->normalize();
        for ($level = 0; $level < 64; ++$level) {
            static::assertIsArray($value);
            static::assertCount(1, $value);
            $value = $value[0];
        }
        static::assertSame(7, $value);
    }

    /**
     * The bounds are checked by normalize(): a document that is never normalized still decodes, and its dimensions
     * can still be read.
     */
    #[Test]
    public function aShapeOverTheBoundsStillDecodes(): void
    {
        $object = $this->decode(self::multiDimensionalArray(40, [4, 1, 1, 1], self::values(4, true)));

        static::assertInstanceOf(RowMajorMultiDimensionalArrayTag::class, $object);
        static::assertSame([4, 1, 1, 1], $object->getDimensions());
        static::assertSame([0, 0, 0, 0], $object->getFlatValues());
    }

    /**
     * @return iterable<string, array{int, array<int, int>, string, array<int, mixed>}>
     */
    public static function legitimateShapes(): iterable
    {
        yield 'a column vector' => [40, [2, 1], "\x01\x02", [[1], [2]]];
        yield 'a column vector, column-major' => [1040, [2, 1], "\x01\x02", [[1], [2]]];
        yield 'two singleton dimensions last' => [40, [2, 1, 1], "\x01\x02", [[[1]], [[2]]]];
        yield 'a batch of column vectors' => [40, [2, 3, 1], "\x01\x02\x03\x04\x05\x06", [[[1], [2], [3]], [[4], [5], [6]]]];
        yield 'a batch of column vectors, column-major' => [1040, [2, 3, 1], "\x01\x02\x03\x04\x05\x06", [[[1], [3], [5]], [[2], [4], [6]]]];
        yield 'a singleton dimension first' => [40, [1, 2, 2], "\x01\x02\x03\x04", [[[1, 2], [3, 4]]]];
        yield 'a singleton dimension in the middle' => [40, [2, 1, 2], "\x01\x02\x03\x04", [[[1, 2]], [[3, 4]]]];
        yield 'a single value' => [40, [1], "\x05", [5]];
        yield 'no value' => [40, [0], '', []];
        yield 'no value, then a dimension' => [40, [0, 5], '', []];
    }

    /**
     * @param array<int, int>   $dimensions
     * @param array<int, mixed> $expected
     */
    #[DataProvider('legitimateShapes')]
    #[Test]
    public function aLegitimateShapeIsFolded(int $tag, array $dimensions, string $values, array $expected): void
    {
        $object = $this->decode(self::multiDimensionalArray($tag, $dimensions, self::uint8Array($values)));

        static::assertInstanceOf(
            $tag === 40 ? RowMajorMultiDimensionalArrayTag::class : ColumnMajorMultiDimensionalArrayTag::class,
            $object
        );
        static::assertSame($expected, $object->normalize());
    }

    /**
     * An RGB image of 224 x 224 pixels, the input size of most image classification models.
     */
    #[Test]
    public function anImageSizedArrayIsFolded(): void
    {
        $pixels = '';
        foreach (range(0, 224 * 224 - 1) as $pixel) {
            $pixels .= chr($pixel % 256) . chr(($pixel >> 8) % 256) . "\xFF";
        }
        $object = $this->decode(self::multiDimensionalArray(40, [224, 224, 3], self::uint8Array($pixels)));

        $image = $object->normalize();
        static::assertCount(224, $image);
        $secondRow = $image[1];
        $lastRow = $image[223];
        static::assertIsArray($secondRow);
        static::assertIsArray($lastRow);
        static::assertCount(224, $lastRow);
        // The pixel at row 1, column 2 is the 226th: 226 % 256 = 226, 226 >> 8 = 0.
        static::assertSame([226, 0, 255], $secondRow[2]);
        // The last one is the 50 175th: 50175 % 256 = 255, 50175 >> 8 = 195.
        static::assertSame([255, 195, 255], $lastRow[223]);
    }

    /**
     * A multi-dimensional array is still accepted as a map key; it cannot be addressed through a PHP offset, which
     * is what happens to any key that normalizes to an array.
     */
    #[Test]
    public function aLegitimateShapeIsStillAcceptedAsAMapKey(): void
    {
        $key = self::multiDimensionalArray(40, [2, 1], self::uint8Array("\x01\x02"));
        $object = $this->getDecoder()
            ->decode(StringStream::create(self::head(5, 1) . $key . self::head(0, 0)));

        static::assertSame(self::head(5, 1) . $key . self::head(0, 0), (string) $object);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function tags(): iterable
    {
        yield 'row-major' => [40];
        yield 'column-major' => [1040];
    }

    /**
     * Each level is the shape [1000, 1], which fits its own bound, and costs eight bytes; but the values of each level
     * are the arrays the level below already built, and wrapping them again adds a thousand arrays per level. 400
     * levels of [2000, 1], 5.2 kB, took 166 MB.
     */
    #[DataProvider('tags')]
    #[Test]
    public function aMultiDimensionalArrayAsTheValuesOfAnotherIsRejected(int $tag): void
    {
        $object = $this->decode(self::nestedMultiDimensionalArrays($tag, 1000, 100));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid values. Expected a List object, a typed array tag or a homogeneous array tag.');
        $object->normalize();
    }

    #[DataProvider('tags')]
    #[Test]
    public function aMapKeyMadeOfNestedMultiDimensionalArraysIsRejectedWhileDecoding(int $tag): void
    {
        $key = self::nestedMultiDimensionalArrays($tag, 1000, 100);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid values. Expected a List object, a typed array tag or a homogeneous array tag.');
        $this->getDecoder()
            ->decode(StringStream::create(self::head(5, 1) . $key . self::head(0, 0)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreNotAFlatArray(): iterable
    {
        $inner = self::multiDimensionalArray(40, [2], self::uint8Array("\x01\x02"));
        yield 'a row-major array' => [$inner];
        yield 'a column-major array' => [self::multiDimensionalArray(1040, [2], self::uint8Array("\x01\x02"))];
        yield 'a row-major array behind a shareable tag' => [self::head(6, 28) . $inner];
        yield 'a plain array behind an unregistered tag' => [self::head(6, 100000) . self::head(4, 2) . "\x01\x02"];
    }

    /**
     * RFC 8746 section 3.1.1: the second array is "any one of a CBOR array of major type 4, a Typed Array, or a
     * Homogeneous Array".
     */
    #[DataProvider('valuesThatAreNotAFlatArray')]
    #[Test]
    public function valuesThatAreNotAFlatArrayAreRejected(string $values): void
    {
        $object = $this->decode(self::multiDimensionalArray(40, [2], $values));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid values. Expected a List object, a typed array tag or a homogeneous array tag.');
        $object->normalize();
    }

    #[Test]
    public function aHomogeneousArrayIsFolded(): void
    {
        // 40([[2, 2], 41([1, 2, 3, 4])])
        $object = $this->decode(self::multiDimensionalArray(40, [2, 2], self::head(6, 41) . self::head(4, 4) . "\x01\x02\x03\x04"));

        static::assertSame([['1', '2'], ['3', '4']], $object->normalize());
    }

    /**
     * The restriction is on the array of values, not on what it holds: a multi-dimensional array may still be one of
     * the values of a plain array, where it costs the bytes it occupies.
     */
    #[Test]
    public function aMultiDimensionalArrayMayBeOneOfTheValues(): void
    {
        // 40([[1], [40([[2], 64(h'0102')])]])
        $inner = self::multiDimensionalArray(40, [2], self::uint8Array("\x01\x02"));
        $object = $this->decode(self::multiDimensionalArray(40, [1], self::head(4, 1) . $inner));

        static::assertSame([[1, 2]], $object->normalize());
    }

    private function decode(string $document): AbstractMultiDimensionalArrayTag
    {
        $object = $this->getDecoder()
            ->decode(StringStream::create($document));
        static::assertInstanceOf(AbstractMultiDimensionalArrayTag::class, $object);
        static::assertInstanceOf(Normalizable::class, $object);

        return $object;
    }

    /**
     * Head of a data item: the major type, then the argument in the shortest form that holds it.
     */
    private static function head(int $majorType, int $argument): string
    {
        if ($argument < 24) {
            return chr($majorType << 5 | $argument);
        }
        if ($argument < 256) {
            return chr($majorType << 5 | 24) . chr($argument);
        }
        if ($argument < 65536) {
            return chr($majorType << 5 | 25) . pack('n', $argument);
        }

        return chr($majorType << 5 | 26) . pack('N', $argument);
    }

    /**
     * @param array<int, int> $dimensions
     */
    private static function multiDimensionalArray(int $tag, array $dimensions, string $values): string
    {
        $document = self::head(6, $tag) . self::head(4, 2) . self::head(4, count($dimensions));
        foreach ($dimensions as $dimension) {
            $document .= self::head(0, $dimension);
        }

        return $document . $values;
    }

    /**
     * A typed array of $values zeros, wrapped $levels times in the shape [$values, 1].
     */
    private static function nestedMultiDimensionalArrays(int $tag, int $values, int $levels): string
    {
        $document = self::uint8Array(str_repeat("\x00", $values));
        for ($level = 0; $level < $levels; ++$level) {
            $document = self::multiDimensionalArray($tag, [$values, 1], $document);
        }

        return $document;
    }

    /**
     * Tag 64, one unsigned byte per element.
     */
    private static function uint8Array(string $bytes): string
    {
        return self::head(6, 64) . self::head(2, strlen($bytes)) . $bytes;
    }

    /**
     * Zeros, either as a plain array of integers or as a typed array.
     */
    private static function values(int $count, bool $typedArray): string
    {
        return $typedArray
            ? self::uint8Array(str_repeat("\x00", $count))
            : self::head(4, $count) . str_repeat("\x00", $count);
    }
}
