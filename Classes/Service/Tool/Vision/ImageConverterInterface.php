<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use TYPO3\CMS\Core\Resource\File;

/**
 * Makes a new image of a file, as TYPO3's file processing does it, and keeps no
 * copy of it.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
interface ImageConverterInterface
{
    /**
     * The bytes of the new image, or null when there is none: the file has the
     * wanted size and format already, or it could not be converted.
     *
     * @param array<string, int|string> $configuration the processing configuration, as
     *                                                 for File::process(). The entry
     *                                                 additionalParameters comes behind
     *                                                 core's own parameters, and only when
     *                                                 core selects a frame of an animation
     */
    public function convert(File $file, array $configuration): ?string;
}
