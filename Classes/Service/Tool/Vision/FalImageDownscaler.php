<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;

/**
 * Downscales a file of the storage with TYPO3's image functions. The scaled image
 * is in no public folder and in no table: TYPO3's file processing would keep it
 * where the web server hands it out, also for a file it does not hand out
 * (ADR-338). So each call scales again.
 *
 * Without a scaled image the original is read. The result is therefore measured
 * rather than trusted, and an image that is still too large is not sent.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class FalImageDownscaler implements ImageDownscalerInterface
{
    /** What a file may weigh and still become a PNG. */
    private const HEAVY_BYTES = 512 * 1024;

    public function __construct(
        private ImageConverterInterface $converter,
        private ?LoggerInterface $logger = null,
    ) {}

    public function dataUri(File $file, int $maxEdge, ?Area $crop = null): ?string
    {
        $options = ['maxWidth' => $maxEdge, 'maxHeight' => $maxEdge];
        if ($crop instanceof Area) {
            $options['crop'] = $crop;
        }

        try {
            [$extension, $parameters] = $this->format($file);
            $bytes                    = $this->converter->convert($file->getForLocalProcessing(false), $extension, $parameters, $options);
            if ($bytes === null && $crop instanceof Area) {
                // What an editor cut away must not leave because nothing cut it.
                return null;
            }

            $bytes ??= $file->getContents();
        } catch (Throwable $exception) {
            $this->logger?->warning('An image could not be downscaled for a vision action', ['file' => $file->getUid(), 'exception' => $exception]);

            return null;
        }

        return $this->encode($bytes, $maxEdge);
    }

    /**
     * The format of the copy, and the parameters for the image processor. The
     * parameters make core create a copy of an image within the bound too. Core
     * turns it upright on the way, and the direction of a photo is part of the
     * metadata that does not leave (ADR-338).
     *
     * A JPEG stays one, and WebP and AVIF become one: a photo of 100 KB in these
     * formats is a PNG of more than 1 MB. Any other heavy file becomes a JPEG
     * too. The bound is on the edge, and a PNG within it can hold any number of
     * bytes. Those bytes stay in the run until its card is decided, and the inbox
     * loads every waiting run. A JPEG has no transparency, and without a
     * background a black logo would stand on black.
     *
     * Everything else becomes a PNG, a GIF of any weight with its first frame:
     * Gemini takes no GIF, and an animation within the bound could otherwise go
     * out at any size.
     *
     * @return array{'jpg'|'png', string}
     */
    private function format(File $file): array
    {
        $extension = strtolower($file->getExtension());
        if (in_array($extension, ['jpg', 'jpeg'], true)) {
            return ['jpg', '-strip'];
        }

        $becomesJpeg = in_array($extension, ['webp', 'avif'], true)
            || ($extension !== 'gif' && $file->getSize() > self::HEAVY_BYTES);

        return $becomesJpeg ? ['jpg', '-strip -background white -flatten'] : ['png', '-strip'];
    }

    /**
     * Public for the checks that matter: what leaves the installation is cut
     * down to its pixels and measured here, whatever the processing reported.
     * PNG and JPEG are the formats every vision provider of this extension
     * accepts, and the only ones that pass.
     */
    public function encode(string $bytes, int $maxEdge): ?string
    {
        $pixels = ImagePixels::of($bytes);
        $size   = $pixels !== null ? getimagesizefromstring($pixels) : false;
        if ($size === false || max($size[0], $size[1]) > $maxEdge) {
            $this->logger?->warning('An image is not sent to a model: it could not be brought to the configured size');

            return null;
        }

        return 'data:' . $size['mime'] . ';base64,' . base64_encode((string) $pixels);
    }
}
