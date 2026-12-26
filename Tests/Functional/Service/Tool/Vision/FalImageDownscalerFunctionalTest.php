<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Vision;

use FilesystemIterator;
use Netresearch\NrLlm\Service\Tool\Vision\FalImageDownscaler;
use Netresearch\NrLlm\Service\Tool\Vision\PrivateImageConverter;
use Netresearch\NrLlm\Tests\Fixture\ImageFilesWithMetadata;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use Netresearch\NrLlm\Tests\Functional\Service\Tool\Vision\Fixtures\GdImageProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\GraphicalFunctions;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * TYPO3's own image functions against a real file: the bytes that would be sent are
 * an image of the configured size (ADR-235), and no copy of it stays (ADR-338).
 */
#[CoversClass(FalImageDownscaler::class)]
#[CoversClass(PrivateImageConverter::class)]
final class FalImageDownscalerFunctionalTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importFixture('BeUsers.csv');
        $this->setUpBackendUser(1);
    }

    protected function tearDown(): void
    {
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['fal']['processors']['NrLlmGdFixture']);
        parent::tearDown();
    }

    /**
     * Without an image processor the original is read, and the GPS position of a
     * photo is in there (ADR-338).
     */
    #[Test]
    #[DataProvider('smallImagesWithMetadata')]
    public function aSmallImageLeavesWithoutItsMetadata(string $name, string $bytes, string $type): void
    {
        self::assertStringContainsString('TestCam', $bytes);

        $dataUri = $this->downscaler()->dataUri($this->fileWith($name, $bytes), 1024);

        self::assertNotNull($dataUri);
        self::assertStringStartsWith('data:' . $type . ';base64,', $dataUri);
        $sent = base64_decode(explode(',', $dataUri)[1], true);
        self::assertIsString($sent);
        self::assertStringNotContainsString('TestCam', $sent);
        self::assertStringNotContainsString('Exif', $sent);
        self::assertStringNotContainsString('eXIf', $sent);
        self::assertSame(
            array_slice((array) getimagesizefromstring($bytes), 0, 2),
            array_slice((array) getimagesizefromstring($sent), 0, 2),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function smallImagesWithMetadata(): iterable
    {
        yield 'a JPEG' => ['photo-with-place.jpg', ImageFilesWithMetadata::jpeg(), 'image/jpeg'];
        yield 'a PNG' => ['photo-with-place.png', ImageFilesWithMetadata::png(), 'image/png'];
    }

    /**
     * TYPO3's file processing would keep the copy in the public folder for
     * processed files, also of a file that the web server does not hand out. The
     * processor of this test needs no program, so that copy would exist here.
     */
    #[Test]
    public function noCopyStaysInTheInstallation(): void
    {
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['fal']['processors']['NrLlmGdFixture'] = [
            'className' => GdImageProcessor::class,
            'after'     => ['DeferredBackendImageProcessor'],
            'before'    => ['LocalImageProcessor'],
        ];
        $file   = $this->fileWith('vision-small.png', ImageFilesWithMetadata::png());
        $before = $this->filesOfTheInstallation();

        self::assertNotNull($this->downscaler()->dataUri($file, 1024));

        self::assertSame($before, $this->filesOfTheInstallation());
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->count('*', 'sys_file_processedfile', []));
    }

    #[Test]
    public function aLargeImageLeavesAtTheConfiguredSize(): void
    {
        $this->useTheImageProcessorOfThisMachine();
        // A backend request is where core defers processing to a browser, and
        // where this class has to get its bytes all the same.
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.org/typo3/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $file   = $this->fileWith('vision-large.png', $this->halfRedHalfBlue());
        $before = $this->filesOfTheInstallation();

        $size = getimagesizefromstring($this->sent($this->downscaler()->dataUri($file, 32), 'image/png'));

        self::assertNotFalse($size);
        self::assertSame([32, 20], array_slice($size, 0, 2));
        self::assertSame($before, $this->filesOfTheInstallation());
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->count('*', 'sys_file_processedfile', []));
    }

    #[Test]
    public function onlyTheCropAreaLeaves(): void
    {
        $this->useTheImageProcessorOfThisMachine();
        $file = $this->fileWith('vision-crop.png', $this->halfRedHalfBlue());

        $image = imagecreatefromstring($this->sent($this->downscaler()->dataUri($file, 32, new Area(160.0, 0.0, 160.0, 200.0)), 'image/png'));

        self::assertNotFalse($image);
        self::assertSame([26, 32], [imagesx($image), imagesy($image)]);
        foreach ([[1, 1], [24, 30]] as [$x, $y]) {
            $colour = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
            self::assertGreaterThan(200, $colour['blue']);
            self::assertLessThan(50, $colour['red']);
        }
    }

    /**
     * Core takes a file that is already in its folder for the result. Then no
     * private one is made, and the image would not leave.
     */
    #[Test]
    public function aCopyThatCoreMadeBeforeIsNoObstacle(): void
    {
        $this->useTheImageProcessorOfThisMachine();
        $file = $this->fileWith('vision-twice.png', $this->halfRedHalfBlue());
        self::assertNotNull((new GraphicalFunctions())->resize($file->getForLocalProcessing(false), 'png', '', '', '-strip', ['maxWidth' => 32, 'maxHeight' => 32]));

        self::assertNotNull($this->downscaler()->dataUri($file, 32));
    }

    /**
     * An administrator can switch off GFX/processor_allowFrameSelection.
     * ImageMagick then writes a file for each frame, next to the one that is
     * read and deleted. A script stands in for it, so that this runs everywhere.
     */
    #[Test]
    public function anAnimationLeavesNoFrameBehind(): void
    {
        $program = Environment::getVarPath() . '/image-processor/convert';
        self::assertTrue(mkdir(dirname($program), 0o775, true));
        self::assertNotFalse(file_put_contents(dirname($program) . '/frame.png', $this->halfRedHalfBlue()));
        self::assertNotFalse(file_put_contents($program, <<<'SH'
            #!/bin/sh
            frame="$(dirname "$0")/frame.png"
            for output; do :; done
            case "$*" in
                *'[0]'*) cp "$frame" "$output" ;;
                *) cp "$frame" "${output%.png}-0.png"; cp "$frame" "${output%.png}-1.png" ;;
            esac
            SH));
        self::assertTrue(chmod($program, 0o755));
        $this->useTheImageProcessor('ImageMagick', dirname($program) . '/');
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor_allowFrameSelection'] = false;

        $image = imagecreatetruecolor(320, 200);
        self::assertNotFalse($image);
        ob_start();
        imagegif($image);
        $file   = $this->fileWith('vision-animation.gif', (string) ob_get_clean());
        $before = $this->filesOfTheInstallation();

        self::assertNotNull($this->downscaler()->dataUri($file, 320));

        self::assertSame($before, $this->filesOfTheInstallation());
    }

    /**
     * A file that came by FTP can have a name that an image processor reads as
     * a pattern. The picture of its neighbour must not leave in its place.
     */
    #[Test]
    #[TestWith(['vision?.jpg', 'vision1.jpg'])]
    #[TestWith(['vision[12].jpg', 'vision1.jpg'])]
    #[TestWith(['vision%d.jpg', 'vision0.jpg'])]
    public function theNeighbourOfAFileWithAPatternInItsNameDoesNotLeave(string $name, string $neighbourName): void
    {
        $this->useTheImageProcessorOfThisMachine();
        $neighbour = imagecreatetruecolor(320, 200);
        self::assertNotFalse($neighbour);
        imagefill($neighbour, 0, 0, (int) imagecolorallocate($neighbour, 255, 0, 0));
        ob_start();
        imagejpeg($neighbour);
        $this->fileWith($neighbourName, (string) ob_get_clean());
        $file   = $this->fileWith($name, ImageFilesWithMetadata::jpeg());
        $before = $this->filesOfTheInstallation();

        $sent = $this->sent($this->downscaler()->dataUri($file, 320), 'image/jpeg');

        self::assertSame($this->firstColour(ImageFilesWithMetadata::jpeg()), $this->firstColour($sent));
        self::assertSame($before, $this->filesOfTheInstallation());
    }

    /**
     * The private file goes when the image processor fails too.
     */
    #[Test]
    public function aBrokenImageLeavesNothingBehind(): void
    {
        $this->useTheImageProcessorOfThisMachine();
        $file   = $this->fileWith('vision-broken.png', substr($this->halfRedHalfBlue(), 0, 60));
        $before = $this->filesOfTheInstallation();

        self::assertNull($this->downscaler()->dataUri($file, 32));

        self::assertSame($before, $this->filesOfTheInstallation());
    }

    private function downscaler(): FalImageDownscaler
    {
        return new FalImageDownscaler(new PrivateImageConverter());
    }

    private function fileWith(string $name, string $bytes): File
    {
        $path = Environment::getPublicPath() . '/fileadmin/' . $name;
        self::assertTrue(is_dir(dirname($path)) || mkdir(dirname($path), 0o775, true));
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $file = $this->getService(ResourceFactory::class)->getFileObjectFromCombinedIdentifier('1:/' . $name);
        self::assertInstanceOf(File::class, $file);

        return $file;
    }

    private function halfRedHalfBlue(): string
    {
        $image = imagecreatetruecolor(320, 200);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 159, 199, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 160, 0, 319, 199, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function sent(?string $dataUri, string $type): string
    {
        self::assertNotNull($dataUri);
        self::assertStringStartsWith('data:' . $type . ';base64,', $dataUri);
        $bytes = base64_decode(explode(',', $dataUri)[1], true);
        self::assertIsString($bytes);

        return $bytes;
    }

    /**
     * @return array<string, int>
     */
    private function firstColour(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image);

        return imagecolorsforindex($image, (int) imagecolorat($image, 0, 0));
    }

    /**
     * Every file below the storage, the temporary folder and the private folder
     * for temporary files.
     *
     * @return list<string>
     */
    private function filesOfTheInstallation(): array
    {
        $files = [];
        foreach ([Environment::getPublicPath() . '/fileadmin', Environment::getPublicPath() . '/typo3temp/assets', Environment::getVarPath() . '/transient'] as $folder) {
            if (!is_dir($folder)) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $entry) {
                self::assertInstanceOf(SplFileInfo::class, $entry);
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * A job that has installed a program says so with CI_IMAGE_PROCESSOR. A test
     * that skips there would guard nothing.
     */
    private function useTheImageProcessorOfThisMachine(): void
    {
        foreach (['GraphicsMagick' => 'gm', 'ImageMagick' => 'convert'] as $processor => $program) {
            if (is_executable('/usr/bin/' . $program)) {
                $this->useTheImageProcessor($processor, '/usr/bin/');

                return;
            }
        }

        if (getenv('CI_IMAGE_PROCESSOR') === 'true') {
            self::fail('This job promises an image processor, and neither GraphicsMagick nor ImageMagick is in /usr/bin.');
        }

        self::markTestSkipped('Neither GraphicsMagick nor ImageMagick is installed.');
    }

    private function useTheImageProcessor(string $processor, string $path): void
    {
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor_enabled'] = true;
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = $processor;
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor_path'] = $path;
    }
}
