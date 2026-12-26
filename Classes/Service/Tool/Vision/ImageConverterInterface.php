<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

/**
 * Turns an image file into the bytes of another one without leaving a copy
 * (ADR-338).
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
interface ImageConverterInterface
{
    /**
     * Null when no new image was made: without an image processor, for a file
     * it cannot read or whose path it takes for a pattern, and when it fails.
     *
     * @param string               $path       the image file
     * @param 'jpg'|'png'          $extension  the format of the result
     * @param string               $parameters further parameters for the image processor;
     *                                         never a value of a user
     * @param array<string, mixed> $options    size and crop area, as for File::process()
     */
    public function convert(string $path, string $extension, string $parameters, array $options): ?string;
}
