<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Context\AspectInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;

/**
 * Downscales through TYPO3's file processing, so the result is cached in the
 * storage's processed folder and an image is scaled once however many runs ask.
 *
 * Processing that fails hands back the original file without an error. The
 * result is therefore measured rather than trusted, and an image that is still
 * too large is not sent.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class FalImageDownscaler implements ImageDownscalerInterface
{
    /** What a file may weigh and still become a PNG. */
    private const HEAVY_BYTES = 512 * 1024;

    public function __construct(
        private Context $context,
        private ?LoggerInterface $logger = null,
    ) {}

    public function dataUri(File $file, int $maxEdge, ?Area $crop = null): ?string
    {
        // In a backend request core only queues the processing and scales the
        // image when a browser asks for it. Nobody will, so it has to happen
        // here, as ImageProcessingService does it, and the request gets its
        // deferred processing back afterwards.
        $previous = $this->context->hasAspect('fileProcessing') ? $this->context->getAspect('fileProcessing') : null;
        $this->context->setAspect('fileProcessing', new FileProcessingAspect(false));

        try {
            $processed = $file->process(ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, $this->configuration($file, $maxEdge, $crop));
            // Without an image processor core keeps the original, and a processed
            // file cannot read it when the processing folder is on another storage.
            if ($crop instanceof Area && $processed->usesOriginalFile()) {
                // What an editor cut away must not leave because nothing cut it.
                return null;
            }

            $bytes = $processed->usesOriginalFile() ? $file->getContents() : $processed->getContents();
        } catch (Throwable $exception) {
            $this->logger?->warning('An image could not be downscaled for a vision action', ['file' => $file->getUid(), 'exception' => $exception]);

            return null;
        } finally {
            if ($previous instanceof AspectInterface) {
                $this->context->setAspect('fileProcessing', $previous);
            } else {
                $this->context->unsetAspect('fileProcessing');
            }
        }

        return $this->encode($bytes, $maxEdge);
    }

    /**
     * The parameter makes core create a file for an image within the bound too.
     * Core turns it upright on the way, and the direction of a photo is part of
     * the metadata that does not leave (ADR-338).
     *
     * The format is always named, because an installation can have core turn a
     * JPEG into a WebP (GFX/imageFileConversionFormats).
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
     * @return array<string, Area|int|string>
     */
    private function configuration(File $file, int $maxEdge, ?Area $crop): array
    {
        $extension   = strtolower($file->getExtension());
        $isJpeg      = in_array($extension, ['jpg', 'jpeg'], true);
        $becomesJpeg = in_array($extension, ['webp', 'avif'], true)
            || (!$isJpeg && $extension !== 'gif' && $file->getSize() > self::HEAVY_BYTES);
        $configuration = [
            'maxWidth'             => $maxEdge,
            'maxHeight'            => $maxEdge,
            'fileExtension'        => $isJpeg || $becomesJpeg ? 'jpg' : 'png',
            'additionalParameters' => $becomesJpeg ? '-strip -background white -flatten' : '-strip',
        ];
        if ($crop instanceof Area) {
            $configuration['crop'] = $crop;
        }

        return $configuration;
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
