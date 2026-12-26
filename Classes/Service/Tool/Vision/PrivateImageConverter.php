<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use TYPO3\CMS\Core\Imaging\GraphicalFunctions;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * TYPO3's image functions with a private result (ADR-338).
 *
 * File::process() keeps its result in the folder for processed files, and
 * GraphicalFunctions writes to typo3temp/assets/images. Both are public. Here core
 * still builds the command, for the size, the crop area, the direction, the
 * colours and the quality, and the output goes to var/transient. The file is gone
 * when the method returns.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class PrivateImageConverter implements ImageConverterInterface
{
    public function convert(string $path, string $extension, string $parameters, array $options): ?string
    {
        // The image processor can read these characters as a pattern or as the
        // place of a number, and take another file of the folder. An upload in
        // TYPO3 replaces all of them.
        if (strpbrk($path, '*?[]{}%') !== false) {
            return null;
        }

        $target    = GeneralUtility::tempnam('nr-llm-', '.' . $extension);
        $functions = new class ($target) extends GraphicalFunctions {
            public function __construct(private readonly string $target)
            {
                parent::__construct();
                // An image that core made of the same file must not be taken for ours.
                $this->dontCheckForExistingTempFile = true;
                // Without it ImageMagick writes a file for each frame of an animation,
                // and none of them has the name of the target.
                $this->addFrameSelection = true;
            }

            /**
             * @param string $input
             * @param string $output the public file that core has in mind
             * @param string $params
             * @param int    $frame
             *
             * @return string
             */
            public function imageMagickExec($input, $output, $params, $frame = 0)
            {
                return parent::imageMagickExec($input, $this->target, $params, $frame);
            }
        };

        try {
            // The return value describes the public file, which is never made. Only
            // the private one counts.
            $functions->resize($path, $extension, '', '', $parameters, $options);
            $bytes = file_get_contents($target);

            return $bytes === false || $bytes === '' ? null : $bytes;
        } finally {
            // The path comes from tempnam() above, not from user input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($target);
        }
    }
}
