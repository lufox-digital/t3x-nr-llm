<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Service\Tool\Vision;

use FilesystemIterator;
use GdImage;
use Netresearch\NrLlm\Service\Tool\Vision\FalImageDownscaler;
use Netresearch\NrLlm\Service\Tool\Vision\PrivateImageConverter;
use Netresearch\NrLlm\Tests\Functional\AbstractFunctionalTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\GraphicalFunctions;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * TYPO3's own image functions against a real file: the bytes that would be sent are
 * those of core's file processing, and no copy of the image stays (ADR-235).
 */
#[CoversClass(FalImageDownscaler::class)]
#[CoversClass(PrivateImageConverter::class)]
final class FalImageDownscalerFunctionalTest extends AbstractFunctionalTestCase
{
    private const EDGE = 640;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importFixture('BeUsers.csv');
        $this->setUpBackendUser(1);
        $this->useTheImageProcessorOfThisMachine();
    }

    /**
     * What leaves is what File::process() makes of the file, and the file itself
     * where File::process() keeps it. Nothing of it stays in the installation.
     *
     * @param array<string, string> $format what the downscaler asks for beside the size
     */
    #[Test]
    #[DataProvider('files')]
    public function theBytesOfCoresProcessingLeaveAndNoCopyStays(string $name, string $bytes, bool $original, string $type, array $format = []): void
    {
        // A backend request is where core defers processing to a browser.
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.org/typo3/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $file   = $this->fileWith($name, $bytes);
        $before = $this->filesOfTheInstallation();

        $sent = $this->sent($this->downscaler()->dataUri($file, self::EDGE), $type);

        self::assertSame($before, $this->filesOfTheInstallation());
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->count('*', 'sys_file_processedfile', []));
        self::assertSame($original, $sent === $bytes);
        self::assertSame(hash('sha256', $this->processedByCore($file, $format)), hash('sha256', $sent));
        $size = getimagesizefromstring($sent);
        self::assertNotFalse($size);
        self::assertLessThanOrEqual(self::EDGE, max($size[0], $size[1]));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: string, 4?: array<string, string>}>
     */
    public static function files(): iterable
    {
        $small = self::image(64, 40);
        $large = self::image(1280, 800);
        $noise = self::noise(500, 400);

        yield 'a small JPEG' => ['small.jpg', self::bytes($small, 'jpeg'), true, 'image/jpeg'];
        yield 'a large JPEG' => ['large.jpg', self::bytes($large, 'jpeg'), false, 'image/jpeg'];
        yield 'a large JPEG with a long extension' => ['large.jpeg', self::bytes($large, 'jpeg'), false, 'image/jpeg'];
        yield 'a large JPEG with an extension in upper case' => ['LARGE.JPG', self::bytes($large, 'jpeg'), false, 'image/jpeg'];
        yield 'a heavy JPEG within the bound' => ['heavy.jpg', self::bytes($noise, 'jpeg') . str_repeat("\0", 512 * 1024), true, 'image/jpeg'];
        yield 'a small PNG' => ['small.png', self::bytes($small, 'png'), true, 'image/png'];
        yield 'an image with the size of the bound' => ['bound.png', self::bytes(self::image(self::EDGE, 200), 'png'), true, 'image/png'];
        yield 'an image one pixel over the bound' => ['over.png', self::bytes(self::image(self::EDGE + 1, 200), 'png'), false, 'image/png'];
        yield 'a large PNG' => ['large.png', self::bytes($large, 'png'), false, 'image/png'];
        yield 'a large PNG with transparency' => ['large-transparent.png', self::bytes(self::transparent(1280, 800), 'png'), false, 'image/png'];
        yield 'a heavy PNG without transparency' => ['heavy.png', self::bytes($noise, 'png'), false, 'image/jpeg', ['fileExtension' => 'jpg']];
        yield 'a small GIF' => ['small.gif', self::bytes($small, 'gif'), false, 'image/png', ['fileExtension' => 'png']];
        yield 'a large GIF' => ['large.gif', self::bytes($large, 'gif'), false, 'image/png', ['fileExtension' => 'png']];
        yield 'a small WebP' => ['small.webp', self::bytes($small, 'webp'), true, 'image/webp'];
        yield 'a large WebP' => ['large.webp', self::bytes($large, 'webp'), false, 'image/webp'];
    }

    /**
     * A JPEG has no transparency. Core puts black there, and a dark logo would
     * stand on black.
     */
    #[Test]
    public function aHeavyTransparentPngGetsAWhiteBackground(): void
    {
        $bytes = self::bytes(self::transparent(640, 600, self::noise(640, 400)), 'png');
        self::assertGreaterThan(512 * 1024, strlen($bytes));
        $file = $this->fileWith('heavy-logo.png', $bytes);

        $image = imagecreatefromstring($this->sent($this->downscaler()->dataUri($file, self::EDGE), 'image/jpeg'));

        self::assertNotFalse($image);
        $colour = imagecolorsforindex($image, (int) imagecolorat($image, 320, 590));
        self::assertGreaterThan(250, min($colour['red'], $colour['green'], $colour['blue']));
    }

    /**
     * The white background is for transparent images. Every other heavy image leaves
     * with the bytes of core, whatever the installation and the file bring along.
     *
     * @param array<string, bool> $settings
     */
    #[Test]
    #[DataProvider('heavyImages')]
    public function theWhiteBackgroundChangesNoOtherHeavyImage(string $bytes, array $settings): void
    {
        self::assertGreaterThan(512 * 1024, strlen($bytes));
        $file = $this->fileWith('heavy-image.png', $bytes);

        foreach ($this->installedImageProcessors() as $processor) {
            $this->useTheImageProcessor($processor, '/usr/bin/');
            foreach ($settings as $name => $value) {
                // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
                $GLOBALS['TYPO3_CONF_VARS']['GFX'][$name] = $value;
            }

            $sent = $this->sent($this->downscaler()->dataUri($file, self::EDGE), 'image/jpeg');

            self::assertSame(hash('sha256', $this->convertedByCore($file)), hash('sha256', $sent), $processor);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, bool>}>
     */
    public static function heavyImages(): iterable
    {
        $opaque      = self::bytes(self::noise(500, 400), 'png');
        $transparent = self::bytes(self::transparent(640, 600, self::noise(640, 400)), 'png');

        yield 'an image that was cut out of a larger page' => [self::withPage($opaque, 720, 620, 60, 60), []];
        yield 'an installation that sharpens' => [$opaque, ['processor_effects' => true]];
        yield 'an installation without the selection of a frame' => [$transparent, ['processor_allowFrameSelection' => false]];
    }

    /**
     * Core takes a file that is already in its folder for the result. Then no
     * private one is made, and the image would not leave.
     */
    #[Test]
    public function aCopyThatCoreMadeBeforeIsNoObstacle(): void
    {
        $file = $this->fileWith('twice.png', self::bytes(self::image(1280, 800), 'png'));
        self::assertNotNull((new GraphicalFunctions())->resize($file->getForLocalProcessing(false), 'png', '', '', '', ['maxWidth' => self::EDGE, 'maxHeight' => self::EDGE]));

        self::assertNotNull($this->downscaler()->dataUri($file, self::EDGE));
    }

    /**
     * An administrator can switch off GFX/processor_allowFrameSelection.
     * ImageMagick then writes a file for each frame, and none has the name that
     * was asked for. The GIF is not sent then. A script stands in for the
     * program, so that this runs with GraphicsMagick too.
     */
    #[Test]
    public function anAnimationLeavesNoFrameBehind(): void
    {
        $program = Environment::getVarPath() . '/image-processor/convert';
        self::assertTrue(mkdir(dirname($program), 0o775, true));
        self::assertNotFalse(file_put_contents($program, <<<'SH'
            #!/bin/sh
            for output; do :; done
            stat -c %a "$(dirname "$output")" > "$(dirname "$0")/mode"
            echo frame > "${output%.png}-0.png"
            echo frame > "${output%.png}-1.png"
            SH));
        self::assertTrue(chmod($program, 0o755));
        $this->useTheImageProcessor('ImageMagick', dirname($program) . '/');
        // @phpstan-ignore-next-line $GLOBALS access returns mixed at each nesting level
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor_allowFrameSelection'] = false;
        $file                                                               = $this->fileWith('animation.gif', self::bytes(self::image(64, 40), 'gif'));
        $before                                                             = $this->filesOfTheInstallation();

        self::assertNull($this->downscaler()->dataUri($file, self::EDGE));

        self::assertSame($before, $this->filesOfTheInstallation());
        self::assertStringEndsWith('00', trim((string) file_get_contents(dirname($program) . '/mode')), 'another account can read the private folder');
    }

    /**
     * An installation can lie in a folder whose name looks like a pattern.
     */
    #[Test]
    public function aPrivateFolderWithAPatternInItsPathIsRead(): void
    {
        $file = $this->fileWith('large.jpg', self::bytes(self::image(1280, 800), 'jpeg'));
        $var  = Environment::getVarPath();
        self::moveTheVarFolderTo($var . '/site[1]');
        try {
            $dataUri = $this->downscaler()->dataUri($file, self::EDGE);
        } finally {
            self::moveTheVarFolderTo($var);
        }

        self::assertNotNull($dataUri);
    }

    /**
     * A file that came by FTP can have a name that an image processor reads as a
     * pattern. The file itself leaves, and not the picture of its neighbour.
     */
    #[Test]
    #[TestWith(['photo?.jpg', 'photo1.jpg'])]
    #[TestWith(['photo*.jpg', 'photo1.jpg'])]
    #[TestWith(['photo[12].jpg', 'photo1.jpg'])]
    #[TestWith(['photo{1,2}.jpg', 'photo1.jpg'])]
    #[TestWith(['photo%d.jpg', 'photo0.jpg'])]
    #[TestWith(['folder%d/photo.jpg', 'folder0/photo.jpg'])]
    public function aFileWithAPatternInItsNameLeavesAndNotItsNeighbour(string $name, string $neighbour): void
    {
        $this->fileWith($neighbour, self::bytes(self::image(1280, 800, [255, 0, 0]), 'jpeg'));
        $file   = $this->fileWith($name, self::bytes(self::image(1280, 800, [0, 0, 255]), 'jpeg'));
        $before = $this->filesOfTheInstallation();

        // The two programs read different names as a pattern.
        foreach ($this->installedImageProcessors() as $processor) {
            $this->useTheImageProcessor($processor, '/usr/bin/');

            $image = imagecreatefromstring($this->sent($this->downscaler()->dataUri($file, self::EDGE), 'image/jpeg'));

            self::assertNotFalse($image);
            self::assertSame([640, 400], [imagesx($image), imagesy($image)]);
            $colour = imagecolorsforindex($image, (int) imagecolorat($image, 5, 5));
            self::assertGreaterThan(200, $colour['blue'], $processor);
            self::assertLessThan(50, $colour['red'], $processor);
            self::assertSame($before, $this->filesOfTheInstallation());
        }
    }

    /**
     * The private folder goes when the image processor fails too.
     */
    #[Test]
    public function aBrokenImageLeavesNothingBehind(): void
    {
        $file   = $this->fileWith('broken.png', substr(self::bytes(self::image(1280, 800), 'png'), 0, 60));
        $before = $this->filesOfTheInstallation();

        self::assertNull($this->downscaler()->dataUri($file, self::EDGE));

        self::assertSame($before, $this->filesOfTheInstallation());
    }

    /**
     * @param array<string, string> $format
     */
    private function processedByCore(File $file, array $format): string
    {
        $this->getService(Context::class)->setAspect('fileProcessing', new FileProcessingAspect(false));
        $processed = $file->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, ['maxWidth' => self::EDGE, 'maxHeight' => self::EDGE, ...$format]);

        return $processed->usesOriginalFile() ? $file->getContents() : $processed->getContents();
    }

    /**
     * What core makes of a heavy PNG, and nothing of it kept for the next call.
     */
    private function convertedByCore(File $file): string
    {
        $functions                               = new GraphicalFunctions();
        $functions->dontCheckForExistingTempFile = true;
        $result                                  = $functions->resize($file->getForLocalProcessing(false), 'jpg', '', '', '', ['maxWidth' => self::EDGE, 'maxHeight' => self::EDGE]);
        self::assertNotNull($result);

        return (string) file_get_contents($result->getRealPath());
    }

    /**
     * ImageMagick notes the page of a trimmed image in a chunk of its own.
     */
    private static function withPage(string $png, int $width, int $height, int $left, int $top): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return substr($png, 0, 33) . $chunk('caNv', pack('N4', $width, $height, $left, $top)) . $chunk('oFFs', pack('N2', $left, $top) . "\0") . substr($png, 33);
    }

    private static function moveTheVarFolderTo(string $path): void
    {
        Environment::initialize(Environment::getContext(), Environment::isCli(), Environment::isComposerMode(), Environment::getProjectPath(), Environment::getPublicPath(), $path, Environment::getConfigPath(), Environment::getCurrentScript(), Environment::isWindows() ? 'WINDOWS' : 'UNIX');
    }

    /**
     * @param array{int<0, 255>, int<0, 255>, int<0, 255>} $colour
     */
    private static function image(int $width, int $height, array $colour = [20, 90, 160]): GdImage
    {
        $image = self::canvas($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, ...$colour));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 3), intdiv($height, 3), (int) imagecolorallocate($image, 240, 200, 40));

        return $image;
    }

    /**
     * Pixels that no format can pack.
     */
    private static function noise(int $width, int $height): GdImage
    {
        $image = self::canvas($width, $height);
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
            }
        }

        return $image;
    }

    /**
     * Transparent, with an ellipse or with the given picture at the top.
     */
    private static function transparent(int $width, int $height, ?GdImage $top = null): GdImage
    {
        $image = self::canvas($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        if ($top instanceof GdImage) {
            imagecopy($image, $top, 0, 0, 0, 0, imagesx($top), imagesy($top));
        } else {
            imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 3), intdiv($height, 3), (int) imagecolorallocate($image, 10, 10, 10));
        }

        return $image;
    }

    private static function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        self::assertNotFalse($image);

        return $image;
    }

    private static function bytes(GdImage $image, string $format): string
    {
        ob_start();
        match ($format) {
            'jpeg'  => imagejpeg($image, null, 90),
            'gif'   => imagegif($image),
            'webp'  => imagewebp($image),
            default => imagepng($image),
        };

        return (string) ob_get_clean();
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

    private function sent(?string $dataUri, string $type): string
    {
        self::assertNotNull($dataUri);
        self::assertStringStartsWith('data:' . $type . ';base64,', $dataUri);
        $bytes = base64_decode(explode(',', $dataUri)[1], true);
        self::assertIsString($bytes);

        return $bytes;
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
        $installed = $this->installedImageProcessors();
        if ($installed !== []) {
            $this->useTheImageProcessor($installed[0], '/usr/bin/');

            return;
        }

        if (getenv('CI_IMAGE_PROCESSOR') === 'true') {
            self::fail('This job promises an image processor, and neither GraphicsMagick nor ImageMagick is in /usr/bin.');
        }

        self::markTestSkipped('Neither GraphicsMagick nor ImageMagick is installed.');
    }

    /**
     * @return list<string>
     */
    private function installedImageProcessors(): array
    {
        return array_keys(array_filter(
            ['GraphicsMagick' => 'gm', 'ImageMagick' => 'convert'],
            static fn (string $program): bool => is_executable('/usr/bin/' . $program),
        ));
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
