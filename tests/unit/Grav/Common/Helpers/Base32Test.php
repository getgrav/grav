<?php

use Grav\Common\Helpers\Base32;

/**
 * Tests for {@see \Grav\Common\Helpers\Base32}.
 */
class Base32Test extends \PHPUnit\Framework\TestCase
{
    public function testEncodeRfc4648Vectors(): void
    {
        self::assertSame('', Base32::encode(''));
        self::assertSame('MY', Base32::encode('f'));
        self::assertSame('MZXQ', Base32::encode('fo'));
        self::assertSame('MZXW6', Base32::encode('foo'));
        self::assertSame('MZXW6YQ', Base32::encode('foob'));
        self::assertSame('MZXW6YTB', Base32::encode('fooba'));
        self::assertSame('MZXW6YTBOI', Base32::encode('foobar'));
    }

    public function testDecodeUnpadded(): void
    {
        self::assertSame('', Base32::decode(''));
        self::assertSame('f', Base32::decode('MY'));
        self::assertSame('fo', Base32::decode('MZXQ'));
        self::assertSame('foo', Base32::decode('MZXW6'));
        self::assertSame('foob', Base32::decode('MZXW6YQ'));
        self::assertSame('fooba', Base32::decode('MZXW6YTB'));
        self::assertSame('foobar', Base32::decode('MZXW6YTBOI'));
    }

    public function testDecodePaddedRfc4648Vectors(): void
    {
        self::assertSame('f', Base32::decode('MY======'));
        self::assertSame('fo', Base32::decode('MZXQ===='));
        self::assertSame('foo', Base32::decode('MZXW6==='));
        self::assertSame('foob', Base32::decode('MZXW6YQ='));
        self::assertSame('foobar', Base32::decode('MZXW6YTBOI======'));
    }

    public function testDecodeIgnoresSkippedCharacters(): void
    {
        self::assertSame('foob', Base32::decode('MZXW 6YQ'));
        self::assertSame('foo', Base32::decode("mzxw6\n"));
    }

    public function testDecodeSingleCharacterReturnsEmptyString(): void
    {
        self::assertSame('', Base32::decode('M'));
        self::assertSame('', Base32::decode('========'));
    }

    public function testRoundTrip(): void
    {
        $bytes = random_bytes(37) . "\0";
        self::assertSame($bytes, Base32::decode(Base32::encode($bytes)));
    }
}
