<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Vision;

use Netresearch\NrLlm\Service\Tool\Vision\FalImageDownscaler;
use Netresearch\NrLlm\Service\Tool\Vision\ImageConverterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Resource\File;

/**
 * What leaves the installation is measured, whatever the processing reported.
 * The real scaling is in the functional test of this class.
 */
#[CoversClass(FalImageDownscaler::class)]
final class FalImageDownscalerTest extends TestCase
{
    #[Test]
    public function anImageWithinTheBoundBecomesADataUri(): void
    {
        $bytes = $this->png(10, 5);

        self::assertSame('data:image/png;base64,' . base64_encode($bytes), $this->downscaler()->encode($bytes, 10));
    }

    /**
     * Processing that fails hands back the original without an error, so a
     * 6000-pixel file must not go out as if it had been scaled.
     */
    #[Test]
    public function anImageOverTheBoundIsNotSent(): void
    {
        self::assertNull($this->downscaler()->encode($this->png(11, 5), 10));
        self::assertNull($this->downscaler()->encode($this->png(5, 11), 10));
    }

    #[Test]
    public function somethingThatIsNotAnImageIsNotSent(): void
    {
        self::assertNull($this->downscaler()->encode('', 10));
        self::assertNull($this->downscaler()->encode('<svg xmlns="http://www.w3.org/2000/svg"/>', 10));
    }

    #[Test]
    public function aFormatNoProviderTakesIsNotSent(): void
    {
        // A minimal BMP header: an image to getimagesize, not to a model.
        $bmp = 'BM' . pack('V', 54) . pack('V', 0) . pack('V', 54) . pack('V', 40) . pack('V', 2) . pack('V', 2) . pack('v', 1) . pack('v', 24) . str_repeat("\0", 24);
        self::assertNotFalse(getimagesizefromstring($bmp));

        self::assertNull($this->downscaler()->encode($bmp, 10));
    }

    /**
     * @param array<string, int|string> $expected
     */
    #[Test]
    #[DataProvider('configurations')]
    public function asksForTheBoundAndForAFormatThatProvidersTake(string $extension, int $size, array $expected): void
    {
        $converter = $this->converter($this->png(8, 8));

        self::assertNotNull((new FalImageDownscaler($converter))->dataUri($this->file($extension, $size), 8));
        self::assertSame([$expected], $converter->configurations);
    }

    /**
     * @return iterable<string, array{string, int, array<string, int|string>}>
     */
    public static function configurations(): iterable
    {
        $bound = ['maxWidth' => 8, 'maxHeight' => 8];
        yield 'a PNG of the limit stays one' => ['png', 512 * 1024, $bound];
        yield 'a heavy PNG becomes a JPEG on white' => ['png', 512 * 1024 + 1, [...$bound, 'fileExtension' => 'jpg', 'additionalParameters' => '-background white +repage -flatten']];
        yield 'a heavy WebP becomes a JPEG on white' => ['webp', 512 * 1024 + 1, [...$bound, 'fileExtension' => 'jpg', 'additionalParameters' => '-background white +repage -flatten']];
        yield 'a heavy JPEG stays one' => ['JPG', 900 * 1024, $bound];
        yield 'a GIF becomes a PNG' => ['GIF', 10, [...$bound, 'fileExtension' => 'png']];
        yield 'a heavy GIF becomes a PNG too' => ['gif', 900 * 1024, [...$bound, 'fileExtension' => 'png']];
    }

    #[Test]
    public function anImageWithoutANewOneIsReadFromTheOriginal(): void
    {
        self::assertSame(
            'data:image/png;base64,' . base64_encode($this->png(8, 5)),
            $this->downscaler()->dataUri($this->file('png', 100, $this->png(8, 5)), 8),
        );
    }

    /**
     * Core reads the original too when its processing throws.
     */
    #[Test]
    public function aConversionThatThrowsLeavesTheOriginalToTheMeasurement(): void
    {
        $converter = self::createStub(ImageConverterInterface::class);
        $converter->method('convert')->willThrowException(new RuntimeException('no imagemagick', 1798000012));
        $downscaler = new FalImageDownscaler($converter);

        self::assertNotNull($downscaler->dataUri($this->file('png', 100, $this->png(8, 8)), 8));
        self::assertNull($downscaler->dataUri($this->file('png', 100, $this->png(9, 8)), 8));
    }

    #[Test]
    public function aFileThatCannotBeReadIsNotSent(): void
    {
        $file = self::createStub(File::class);
        $file->method('getContents')->willThrowException(new RuntimeException('storage offline', 1798000013));

        self::assertNull($this->downscaler()->dataUri($file, 8));
    }

    #[Test]
    public function aGifThatStayedOneIsNotSent(): void
    {
        self::assertNull($this->downscaler()->encode('GIF89a' . pack('v', 8) . pack('v', 8) . str_repeat("\0", 8), 10));
    }

    private function downscaler(): FalImageDownscaler
    {
        return new FalImageDownscaler($this->converter(null));
    }

    /**
     * @return ImageConverterInterface&object{configurations: list<array<string, int|string>>}
     */
    private function converter(?string $bytes): ImageConverterInterface
    {
        return new class ($bytes) implements ImageConverterInterface {
            /** @var list<array<string, int|string>> */
            public array $configurations = [];

            public function __construct(private readonly ?string $bytes) {}

            public function convert(File $file, array $configuration): ?string
            {
                $this->configurations[] = $configuration;

                return $this->bytes;
            }
        };
    }

    private function file(string $extension, int $size, string $contents = ''): File
    {
        $file = self::createStub(File::class);
        $file->method('getExtension')->willReturn($extension);
        $file->method('getSize')->willReturn($size);
        $file->method('getContents')->willReturn($contents);

        return $file;
    }

    /**
     * A PNG header is all getimagesize and finfo read.
     */
    private function png(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('N', $width) . pack('N', $height)
            . "\x08\x02\x00\x00\x00" . pack('N', 0);
    }
}
