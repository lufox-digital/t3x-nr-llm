<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Vision;

use Netresearch\NrLlm\Service\Tool\Vision\FalImageDownscaler;
use Netresearch\NrLlm\Service\Tool\Vision\ImageConverterInterface;
use Netresearch\NrLlm\Tests\Fixture\ImageFilesWithMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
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

        self::assertSame('data:image/png;base64,' . base64_encode($bytes), (new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode($bytes, 10));
    }

    /**
     * Processing that fails hands back the original without an error, so a
     * 6000-pixel file must not go out as if it had been scaled.
     */
    #[Test]
    public function anImageOverTheBoundIsNotSent(): void
    {
        self::assertNull((new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode($this->png(11, 5), 10));
        self::assertNull((new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode($this->png(5, 11), 10));
    }

    #[Test]
    public function somethingThatIsNotAnImageIsNotSent(): void
    {
        self::assertNull((new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode('', 10));
        self::assertNull((new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode('<svg xmlns="http://www.w3.org/2000/svg"/>', 10));
    }

    #[Test]
    public function aFormatNoProviderTakesIsNotSent(): void
    {
        // A minimal BMP header: an image to getimagesize, not to a model.
        $bmp = 'BM' . pack('V', 54) . pack('V', 0) . pack('V', 54) . pack('V', 40) . pack('V', 2) . pack('V', 2) . pack('v', 1) . pack('v', 24) . str_repeat("\0", 24);
        self::assertNotFalse(getimagesizefromstring($bmp));

        self::assertNull((new FalImageDownscaler(self::createStub(ImageConverterInterface::class)))->encode($bmp, 10));
    }

    #[Test]
    public function asksForTheBoundOnBothEdges(): void
    {
        self::assertNotNull($this->downscalerExpecting('png', '-strip', ['maxWidth' => 8, 'maxHeight' => 8])->dataUri($this->file('png'), 8));
    }

    #[Test]
    public function aCropGoesAlong(): void
    {
        $crop = new Area(1.0, 2.0, 3.0, 4.0);

        self::assertNotNull($this->downscalerExpecting('jpg', '-strip', ['maxWidth' => 8, 'maxHeight' => 8, 'crop' => $crop])->dataUri($this->file('jpg'), 8, $crop));
    }

    /**
     * An installation without an image processor makes no copy. The original
     * still leaves, and its metadata still stays.
     */
    #[Test]
    #[DataProvider('originalsWithMetadata')]
    public function anOriginalIsCutToItsPixels(string $original): void
    {
        $file       = $this->file('jpg', $original);
        $downscaler = new FalImageDownscaler($this->converterReturning(null));

        $dataUri = $downscaler->dataUri($file, 16);

        self::assertNotNull($dataUri);
        self::assertStringNotContainsString('TestCam', (string) base64_decode(explode(',', $dataUri)[1], true));
        self::assertNull($downscaler->dataUri($file, 7));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function originalsWithMetadata(): iterable
    {
        yield 'a JPEG' => [ImageFilesWithMetadata::jpeg()];
        yield 'a PNG' => [ImageFilesWithMetadata::png()];
    }

    /**
     * The converter gets the file, and the copy it made is what leaves.
     */
    #[Test]
    public function theCopyLeavesAndNotTheOriginal(): void
    {
        $converter = $this->createMock(ImageConverterInterface::class);
        $converter->expects(self::once())->method('convert')->with('/storage/photo.png')->willReturn($this->png(4, 2));

        self::assertSame(
            'data:image/png;base64,' . base64_encode($this->png(4, 2)),
            (new FalImageDownscaler($converter))->dataUri($this->file('png', $this->png(8, 8)), 8),
        );
    }

    #[Test]
    #[TestWith(['GIF', '-strip', 'png'])]
    #[TestWith(['svg', '-strip', 'png'])]
    #[TestWith(['webp', '-strip -background white -flatten', 'jpg'])]
    #[TestWith(['avif', '-strip -background white -flatten', 'jpg'])]
    public function anotherFormatIsAskedForAsAFormatEveryModelTakes(string $extension, string $parameters, string $format): void
    {
        self::assertNotNull($this->downscalerExpecting($format, $parameters)->dataUri($this->file($extension), 8));
    }

    #[Test]
    public function aHeavyFileIsAskedForAsAJpeg(): void
    {
        self::assertNotNull($this->downscalerExpecting('jpg', '-strip -background white -flatten')->dataUri($this->file('png', '', 512 * 1024 + 1), 8));
    }

    #[Test]
    #[TestWith(['png', 512 * 1024, 'png'])]
    #[TestWith(['JPG', 900 * 1024, 'jpg'])]
    #[TestWith(['jpeg', 1024, 'jpg'])]
    #[TestWith(['gif', 900 * 1024, 'png'])]
    public function aFileOfTheLimitAndAHeavyJpegKeepTheirFormat(string $extension, int $size, string $format): void
    {
        self::assertNotNull($this->downscalerExpecting($format, '-strip')->dataUri($this->file($extension, '', $size), 8));
    }

    #[Test]
    public function aGifOrWebpThatStayedOneIsNotSent(): void
    {
        $downscaler = new FalImageDownscaler(self::createStub(ImageConverterInterface::class));

        self::assertNull($downscaler->encode('GIF89a' . pack('v', 8) . pack('v', 8) . str_repeat("\0", 8), 10));
        self::assertNull($downscaler->encode(base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', true), 10));
    }

    /**
     * What an editor cut away must not leave because no processor cut it.
     */
    #[Test]
    public function anOriginalInPlaceOfACropIsNotSent(): void
    {
        $file       = $this->file('png', $this->png(8, 8));
        $downscaler = new FalImageDownscaler($this->converterReturning(null));

        self::assertNotNull($downscaler->dataUri($file, 8));
        self::assertNull($downscaler->dataUri($file, 8, new Area(0.0, 0.0, 4.0, 4.0)));
    }

    #[Test]
    public function aProcessorThatThrowsSendsNothing(): void
    {
        $converter = self::createStub(ImageConverterInterface::class);
        $converter->method('convert')->willThrowException(new RuntimeException('no space left', 1798000012));

        self::assertNull((new FalImageDownscaler($converter))->dataUri($this->file('png', $this->png(8, 8)), 8));
    }

    private function file(string $extension, string $contents = '', int $size = 1024): File
    {
        $file = self::createStub(File::class);
        $file->method('getExtension')->willReturn($extension);
        $file->method('getSize')->willReturn($size);
        $file->method('getContents')->willReturn($contents);
        $file->method('getForLocalProcessing')->willReturn('/storage/photo.' . $extension);

        return $file;
    }

    private function converterReturning(?string $bytes): ImageConverterInterface
    {
        $converter = self::createStub(ImageConverterInterface::class);
        $converter->method('convert')->willReturn($bytes);

        return $converter;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function downscalerExpecting(string $format, string $parameters, array $options = ['maxWidth' => 8, 'maxHeight' => 8]): FalImageDownscaler
    {
        $converter = $this->createMock(ImageConverterInterface::class);
        $converter->expects(self::once())
            ->method('convert')
            ->with(self::anything(), $format, $parameters, $options)
            ->willReturn($this->png(8, 8));

        return new FalImageDownscaler($converter);
    }

    /**
     * A PNG header is all getimagesize and finfo read.
     */
    private function png(int $width, int $height): string
    {
        $file = "\x89PNG\r\n\x1a\n";
        $rows = (string) gzcompress(str_repeat("\0" . str_repeat("\x80", 3 * $width), $height));
        foreach (['IHDR' => pack('NN', $width, $height) . "\x08\x02\x00\x00\x00", 'IDAT' => $rows, 'IEND' => ''] as $name => $data) {
            $file .= pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data));
        }

        return $file;
    }
}
