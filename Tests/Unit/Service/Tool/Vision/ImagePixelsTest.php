<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Vision;

use Netresearch\NrLlm\Service\Tool\Vision\ImagePixels;
use Netresearch\NrLlm\Tests\Fixture\ImageFilesWithMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What draws the image stays, everything else goes (ADR-338).
 */
#[CoversClass(ImagePixels::class)]
final class ImagePixelsTest extends TestCase
{
    /**
     * A scan with the value FF in it, a restart mark, and a second scan after
     * another table, as a progressive JPEG has them.
     */
    private const TABLE = "\xFF\xDB\x00\x04qq";

    private const FRAME = "\xFF\xC2\x00\x05fff";

    private const SCAN = "\xFF\xDA\x00\x04ss\x12\xFF\x00\x34\xFF\xD0\x56";

    private const ADOBE = "\xFF\xEE\x00\x0EAdobe1234567";

    #[Test]
    #[DataProvider('filesWithMetadata')]
    public function theMetadataGoesAndTheImageStays(string $bytes): void
    {
        self::assertStringContainsString('TestCam', $bytes);

        $pixels = ImagePixels::of($bytes);

        self::assertNotNull($pixels);
        self::assertStringNotContainsString('TestCam', $pixels);
        self::assertStringNotContainsString('Exif', $pixels);
        self::assertStringNotContainsString('eXIf', $pixels);
        self::assertSame($this->colours($bytes), $this->colours($pixels));
        self::assertSame($pixels, ImagePixels::of($pixels));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesWithMetadata(): iterable
    {
        yield 'a JPEG with a GPS position and a comment' => [ImageFilesWithMetadata::jpeg()];
        yield 'a progressive JPEG' => [ImageFilesWithMetadata::progressiveJpeg()];
        yield 'a CMYK JPEG' => [ImageFilesWithMetadata::cmykJpeg()];
        yield 'a PNG with a GPS position as text and as Exif data' => [ImageFilesWithMetadata::png()];
        yield 'a PNG with data behind its end' => [ImageFilesWithMetadata::png() . pack('N', 7) . 'IDATTestCam' . pack('N', 0)];
        yield 'a JPEG with a film behind its end' => [ImageFilesWithMetadata::jpeg() . 'ftypmp42 TestCam'];
        yield 'a JPEG with bytes like a scan behind its end' => [ImageFilesWithMetadata::jpeg() . "\0\2\xFF\xDA\0\2TestCam"];
    }

    #[Test]
    public function aJpegKeepsFrameTablesScansAndTheColoursOfAdobe(): void
    {
        $comment = "\xFF\xFE\x00\x09TestCam";
        $preview = "\xFF\xE0\x00\x07JFIF\x00";

        self::assertSame(
            "\xFF\xD8" . self::ADOBE . self::TABLE . self::FRAME . self::SCAN . self::TABLE . self::SCAN . "\xFF\xD9",
            ImagePixels::of("\xFF\xD8" . $preview . $comment . self::ADOBE . "\xFF\xFF" . self::TABLE . self::FRAME . self::SCAN . $comment . self::TABLE . self::SCAN . "\xFF\xD9" . $comment),
        );
    }

    #[Test]
    #[DataProvider('segmentsThatDrawNothing')]
    public function everyOtherSegmentOfAJpegGoes(string $segment): void
    {
        self::assertSame(
            "\xFF\xD8" . self::TABLE . self::FRAME . self::SCAN . "\xFF\xD9",
            ImagePixels::of("\xFF\xD8" . $segment . self::TABLE . self::FRAME . $segment . self::SCAN . "\xFF\xD9"),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function segmentsThatDrawNothing(): iterable
    {
        foreach (range(0xE0, 0xEF) as $kind) {
            yield sprintf('application segment %X', $kind) => ["\xFF" . chr($kind) . "\x00\x09TestCam"];
        }

        yield 'a comment' => ["\xFF\xFE\x00\x09TestCam"];
        yield 'another segment of the length of the one of Adobe' => ["\xFF\xEE\x00\x0ETestCam12345"];
    }

    /**
     * Photoshop writes a longer one. Without it a CMYK image has inverted colours.
     */
    #[Test]
    public function aLongerSegmentOfAdobeIsShortened(): void
    {
        self::assertSame(
            "\xFF\xD8" . self::ADOBE . self::TABLE . self::FRAME . self::SCAN . "\xFF\xD9",
            ImagePixels::of("\xFF\xD8\xFF\xEE\x00\x15Adobe1234567TestCam" . self::TABLE . self::FRAME . self::SCAN . "\xFF\xD9"),
        );
    }

    /**
     * The interval of the restart marks changes how the scan is read.
     */
    #[Test]
    public function aJpegKeepsItsRestartInterval(): void
    {
        $file = "\xFF\xD8" . self::TABLE . self::FRAME . "\xFF\xDD\x00\x04\x00\x01" . self::SCAN . "\xFF\xD9";

        self::assertSame($file, ImagePixels::of($file));
    }

    #[Test]
    public function aPngKeepsHeaderPaletteTransparencyAndData(): void
    {
        $others = '';
        foreach (['tEXt', 'zTXt', 'iTXt', 'eXIf', 'iCCP', 'tIME', 'gAMA', 'pHYs', 'caBX', 'acTL', 'fcTL', 'fdAT'] as $name) {
            $others .= self::chunk($name, 'TestCam');
        }

        $header = self::chunk('IHDR', str_repeat('h', 13));
        $data   = self::chunk('IDAT', 'data');
        $end    = self::chunk('IEND', '');

        self::assertSame(
            "\x89PNG\r\n\x1a\n" . $header . self::chunk('PLTE', 'ppp') . self::chunk('tRNS', 't') . $data . $data . $end,
            ImagePixels::of("\x89PNG\r\n\x1a\n" . $header . $others . self::chunk('PLTE', 'ppp') . self::chunk('tRNS', 't') . $data . $others . $data . $others . $end . $others),
        );
    }

    #[Test]
    #[DataProvider('filesThatCannotBeCut')]
    public function anythingElseIsRefused(string $bytes): void
    {
        self::assertNull(ImagePixels::of($bytes));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesThatCannotBeCut(): iterable
    {
        yield 'nothing' => [''];
        yield 'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"/>'];
        yield 'a WebP' => ['RIFF' . pack('V', 4) . 'WEBP'];
        yield 'a JPEG that ends before its pixels' => ["\xFF\xD8" . self::TABLE . self::FRAME];
        yield 'the start of a JPEG alone' => ["\xFF\xD8"];
        yield 'a JPEG that ends in a mark' => ["\xFF\xD8\xFF"];

        $signature = "\x89PNG\r\n\x1a\n";
        $header    = self::chunk('IHDR', str_repeat('h', 13));
        $data      = self::chunk('IDAT', 'data');
        yield 'a PNG without pixels' => [$signature . $header . self::chunk('IEND', '')];
        yield 'a PNG without an end' => [$signature . $header . $data];
        yield 'a PNG with a chunk that is longer than the file' => [$signature . $header . "\xFF\xFF\xFF\xFFIDATdata" . self::chunk('tEXt', 'TestCam') . self::chunk('IEND', '')];
        yield 'a PNG of Xcode, which other programs cannot read' => [$signature . self::chunk('CgBI', 'xxxx') . $header . $data . self::chunk('IEND', '')];
        yield 'a PNG with a text in its header' => [$signature . self::chunk('IHDR', str_repeat('h', 13) . 'TestCam') . $data . self::chunk('IEND', '')];
        yield 'a PNG with a text in its end' => [$signature . $header . $data . self::chunk('IEND', 'TestCam')];
    }

    private static function chunk(string $name, string $data): string
    {
        return pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data));
    }

    /**
     * The colours with their transparency, also of an image with a palette.
     *
     * @return list<int|false>
     */
    private function colours(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image);
        imagepalettetotruecolor($image);
        $colours = [];
        for ($y = 0; $y < imagesy($image); ++$y) {
            for ($x = 0; $x < imagesx($image); ++$x) {
                $colours[] = imagecolorat($image, $x, $y);
            }
        }

        return $colours;
    }
}
