<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Vision;

use Netresearch\NrLlm\Service\Tool\Vision\FalImageDownscaler;
use Netresearch\NrLlm\Tests\Fixture\ImageFilesWithMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;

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

        self::assertSame('data:image/png;base64,' . base64_encode($bytes), (new FalImageDownscaler(new Context()))->encode($bytes, 10));
    }

    /**
     * Processing that fails hands back the original without an error, so a
     * 6000-pixel file must not go out as if it had been scaled.
     */
    #[Test]
    public function anImageOverTheBoundIsNotSent(): void
    {
        self::assertNull((new FalImageDownscaler(new Context()))->encode($this->png(11, 5), 10));
        self::assertNull((new FalImageDownscaler(new Context()))->encode($this->png(5, 11), 10));
    }

    #[Test]
    public function somethingThatIsNotAnImageIsNotSent(): void
    {
        self::assertNull((new FalImageDownscaler(new Context()))->encode('', 10));
        self::assertNull((new FalImageDownscaler(new Context()))->encode('<svg xmlns="http://www.w3.org/2000/svg"/>', 10));
    }

    #[Test]
    public function aFormatNoProviderTakesIsNotSent(): void
    {
        // A minimal BMP header: an image to getimagesize, not to a model.
        $bmp = 'BM' . pack('V', 54) . pack('V', 0) . pack('V', 54) . pack('V', 40) . pack('V', 2) . pack('V', 2) . pack('v', 1) . pack('v', 24) . str_repeat("\0", 24);
        self::assertNotFalse(getimagesizefromstring($bmp));

        self::assertNull((new FalImageDownscaler(new Context()))->encode($bmp, 10));
    }

    #[Test]
    public function asksForTheBoundOnBothEdges(): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('getContents')->willReturn($this->png(8, 8));

        $file = $this->createMock(File::class);
        $file->expects(self::once())
            ->method('process')
            ->with(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => 8, 'maxHeight' => 8, 'additionalParameters' => '-strip', 'fileExtension' => 'png'])
            ->willReturn($processed);

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
    }

    #[Test]
    public function aCropGoesAlong(): void
    {
        $crop      = new Area(1.0, 2.0, 3.0, 4.0);
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('getContents')->willReturn($this->png(8, 8));

        $file = $this->createMock(File::class);
        $file->method('getExtension')->willReturn('jpg');
        $file->expects(self::once())
            ->method('process')
            ->with(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => 8, 'maxHeight' => 8, 'fileExtension' => 'jpg', 'additionalParameters' => '-strip', 'crop' => $crop])
            ->willReturn($processed);

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8, $crop));
    }

    /**
     * An installation without an image processor gets the original from core.
     * The image still leaves, and its metadata still stays.
     */
    #[Test]
    #[DataProvider('originalsWithMetadata')]
    public function anOriginalFromCoreIsCutToItsPixels(string $original): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('usesOriginalFile')->willReturn(true);
        $file = self::createStub(File::class);
        $file->method('process')->willReturn($processed);
        $file->method('getContents')->willReturn($original);

        $dataUri = (new FalImageDownscaler(new Context()))->dataUri($file, 16);

        self::assertNotNull($dataUri);
        self::assertStringNotContainsString('TestCam', (string) base64_decode(explode(',', $dataUri)[1], true));
        self::assertNull((new FalImageDownscaler(new Context()))->dataUri($file, 7));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function originalsWithMetadata(): iterable
    {
        yield 'a JPEG' => [ImageFilesWithMetadata::jpeg()];
        yield 'a PNG' => [ImageFilesWithMetadata::png()];
    }

    #[Test]
    public function anImageWithinTheBoundIsReadFromTheOriginal(): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('usesOriginalFile')->willReturn(true);
        $processed->method('getContents')->willThrowException(new RuntimeException('processing folder on another storage', 1798000013));

        $file = self::createStub(File::class);
        $file->method('process')->willReturn($processed);
        $file->method('getContents')->willReturn($this->png(8, 8));

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
    }

    #[Test]
    #[TestWith(['GIF', '-strip', 'png'])]
    #[TestWith(['svg', '-strip', 'png'])]
    #[TestWith(['webp', '-strip -background white -flatten', 'jpg'])]
    #[TestWith(['avif', '-strip -background white -flatten', 'jpg'])]
    public function anotherFormatIsAskedForAsAFormatEveryModelTakes(string $extension, string $parameters, string $format): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('getContents')->willReturn($this->png(8, 8));

        $file = $this->createMock(File::class);
        $file->method('getExtension')->willReturn($extension);
        $file->expects(self::once())
            ->method('process')
            ->with(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => 8, 'maxHeight' => 8, 'fileExtension' => $format, 'additionalParameters' => $parameters])
            ->willReturn($processed);

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
    }

    #[Test]
    public function aHeavyFileIsAskedForAsAJpeg(): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('getContents')->willReturn($this->png(8, 8));

        $file = $this->createMock(File::class);
        $file->method('getExtension')->willReturn('png');
        $file->method('getSize')->willReturn(512 * 1024 + 1);
        $file->expects(self::once())
            ->method('process')
            ->with(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => 8, 'maxHeight' => 8, 'additionalParameters' => '-strip -background white -flatten', 'fileExtension' => 'jpg'])
            ->willReturn($processed);

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
    }

    #[Test]
    public function aFileOfTheLimitAndAHeavyJpegKeepTheirFormat(): void
    {
        foreach ([['png', 512 * 1024, ['fileExtension' => 'png']], ['JPG', 900 * 1024, ['fileExtension' => 'jpg']], ['jpeg', 1024, ['fileExtension' => 'jpg']], ['gif', 900 * 1024, ['fileExtension' => 'png']]] as [$extension, $size, $format]) {
            $processed = self::createStub(ProcessedFile::class);
            $processed->method('getContents')->willReturn($this->png(8, 8));

            $file = $this->createMock(File::class);
            $file->method('getExtension')->willReturn($extension);
            $file->method('getSize')->willReturn($size);
            $file->expects(self::once())
                ->method('process')
                ->with(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => 8, 'maxHeight' => 8, 'additionalParameters' => '-strip', ...$format])
                ->willReturn($processed);

            self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
        }
    }

    #[Test]
    public function aGifOrWebpThatStayedOneIsNotSent(): void
    {
        self::assertNull((new FalImageDownscaler(new Context()))->encode('GIF89a' . pack('v', 8) . pack('v', 8) . str_repeat("\0", 8), 10));
        self::assertNull((new FalImageDownscaler(new Context()))->encode(base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', true), 10));
    }

    /**
     * What an editor cut away must not leave because no processor cut it.
     */
    #[Test]
    public function anOriginalInPlaceOfACropIsNotSent(): void
    {
        $processed = self::createStub(ProcessedFile::class);
        $processed->method('usesOriginalFile')->willReturn(true);
        $file = self::createStub(File::class);
        $file->method('process')->willReturn($processed);
        $file->method('getContents')->willReturn($this->png(8, 8));

        self::assertNotNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
        self::assertNull((new FalImageDownscaler(new Context()))->dataUri($file, 8, new Area(0.0, 0.0, 4.0, 4.0)));
    }

    /**
     * The request gets back what it had, also when that was nothing.
     */
    #[Test]
    public function theSettingOfTheRequestIsRestored(): void
    {
        $file = self::createStub(File::class);
        $file->method('process')->willThrowException(new RuntimeException('no imagemagick', 1798000014));

        $context = new Context();
        (new FalImageDownscaler($context))->dataUri($file, 8);
        self::assertFalse($context->hasAspect('fileProcessing'));

        $setting = new FileProcessingAspect(true);
        $context->setAspect('fileProcessing', $setting);
        (new FalImageDownscaler($context))->dataUri($file, 8);
        self::assertSame($setting, $context->getAspect('fileProcessing'));
    }

    #[Test]
    public function aProcessorThatThrowsSendsNothing(): void
    {
        $file = self::createStub(File::class);
        $file->method('process')->willThrowException(new RuntimeException('no imagemagick', 1798000012));

        self::assertNull((new FalImageDownscaler(new Context()))->dataUri($file, 8));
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
