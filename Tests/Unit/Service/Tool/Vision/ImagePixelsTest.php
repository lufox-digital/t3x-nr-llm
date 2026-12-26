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
    }

    /**
     * @return list<int|false>
     */
    private function colours(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image);
        $colours = [];
        for ($y = 0; $y < imagesy($image); ++$y) {
            for ($x = 0; $x < imagesx($image); ++$x) {
                $colours[] = imagecolorat($image, $x, $y);
            }
        }

        return $colours;
    }
}
