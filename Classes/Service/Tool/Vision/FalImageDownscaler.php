<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use Exception;
use finfo;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\Resource\File;

/**
 * Downscales with TYPO3's image functions and keeps no scaled image, so each call
 * scales again.
 *
 * Without a new image the original is read, also when the conversion failed. The
 * result is therefore measured rather than trusted, and an image that is still
 * too large is not sent.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class FalImageDownscaler implements ImageDownscalerInterface
{
    /** The formats every vision provider of this extension accepts. */
    private const SUPPORTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** What a file may weigh and still leave as it is. */
    private const HEAVY_BYTES = 512 * 1024;

    public function __construct(
        private ImageConverterInterface $converter,
        private ?LoggerInterface $logger = null,
    ) {}

    public function dataUri(File $file, int $maxEdge): ?string
    {
        try {
            $bytes = $this->newImage($file, $maxEdge) ?? $file->getContents();
        } catch (Throwable $exception) {
            $this->logger?->warning('An image could not be read for a vision action', ['file' => $file->getUid(), 'exception' => $exception]);

            return null;
        }

        return $this->encode($bytes, $maxEdge);
    }

    /**
     * A failed conversion is no reason to stop: an image within the bound can go
     * out as it is, and a larger one is refused by its size.
     */
    private function newImage(File $file, int $maxEdge): ?string
    {
        try {
            return $this->converter->convert($file, $this->configuration($file, $maxEdge));
        } catch (Exception $exception) {
            $this->logger?->warning('An image could not be downscaled for a vision action', ['file' => $file->getUid(), 'exception' => $exception]);

            return null;
        }
    }

    /**
     * A GIF becomes a PNG of its first frame: Gemini takes no GIF, and an
     * animation within the bound could otherwise go out at any size.
     *
     * A heavy file becomes a JPEG. The bound is on the edge, and a PNG within it
     * stays the original, however many bytes it holds. Those bytes stay in the
     * run until its card is decided, and the inbox loads every waiting run. A
     * JPEG has no transparency: without a background a dark logo can stand on black.
     * +repage drops the page of a trimmed PNG, to which -flatten would enlarge it.
     *
     * @return array<string, int|string>
     */
    private function configuration(File $file, int $maxEdge): array
    {
        $configuration = ['maxWidth' => $maxEdge, 'maxHeight' => $maxEdge];
        $extension     = strtolower($file->getExtension());
        if ($extension === 'gif') {
            $configuration['fileExtension'] = 'png';
        } elseif ($file->getSize() > self::HEAVY_BYTES && !in_array($extension, ['jpg', 'jpeg'], true)) {
            $configuration['fileExtension']        = 'jpg';
            $configuration['additionalParameters'] = '-background white +repage -flatten';
        }

        return $configuration;
    }

    /**
     * Public for the check that matters: what leaves the installation is
     * measured here, whatever the processing reported.
     */
    public function encode(string $bytes, int $maxEdge): ?string
    {
        $size = $bytes !== '' ? getimagesizefromstring($bytes) : false;
        if ($size === false || max($size[0], $size[1]) > $maxEdge) {
            $this->logger?->warning('An image is not sent to a model: it could not be brought to the configured size');

            return null;
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!in_array($type, self::SUPPORTED_TYPES, true)) {
            return null;
        }

        return 'data:' . $type . ';base64,' . base64_encode($bytes);
    }
}
