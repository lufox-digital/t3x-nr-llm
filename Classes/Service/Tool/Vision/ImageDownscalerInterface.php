<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Resource\File;

/**
 * Makes an image fit to send to a language model: small enough (ADR-235) and
 * without its metadata, such as the GPS position of a photo (ADR-338).
 *
 * No copy of the image stays in the installation, so each call scales it again.
 *
 * The caller decides whether the user may read the file. This service does not.
 *
 * @api
 */
interface ImageDownscalerInterface
{
    /**
     * A data URI of the file with its longest edge at `$maxEdge` at most, or
     * null when the file cannot be brought there. A file that is too large is
     * sent smaller or not at all: the original is never the fallback.
     *
     * The result is a PNG or a JPEG that holds the pixels alone, whatever the
     * size and the format of the file.
     *
     * @param Area|null $crop the part of the image to send, in pixels of the file and
     *                        inside of it; null comes back when no image processor can
     *                        cut it out
     */
    public function dataUri(File $file, int $maxEdge, ?Area $crop = null): ?string;
}
