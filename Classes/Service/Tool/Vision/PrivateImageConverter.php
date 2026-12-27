<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Imaging\GraphicalFunctions;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\Processing\ImageCropScaleMaskTask;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * TYPO3's image functions with a private result (ADR-338).
 *
 * File::process() keeps its result in the folder for processed files, and
 * GraphicalFunctions writes to typo3temp/assets/images. Both are public, also for
 * a file that the web server does not hand out. Here core still chooses the format
 * and builds the command, and the output goes to a folder of its own in
 * var/transient. The folder is gone when the method returns.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class PrivateImageConverter implements ImageConverterInterface
{
    /** What an image processor can read as a pattern or as the place of a number. */
    private const PATTERN_CHARACTERS = '*?[]{}%';

    public function convert(File $file, array $configuration): ?string
    {
        $path   = $file->getForLocalProcessing(false);
        $folder = Environment::getVarPath() . '/transient/nr-llm-' . bin2hex(random_bytes(16));
        GeneralUtility::mkdir_deep(dirname($folder));
        // No other account of the machine reads along.
        if (!mkdir($folder, 0o700)) {
            return null;
        }

        try {
            if (strpbrk($path, self::PATTERN_CHARACTERS) !== false) {
                // An upload in TYPO3 replaces these characters. A file that came
                // another way has them, and the image processor could take its
                // neighbour. The copy has a plain name.
                $plain = $folder . '/source.' . $file->getExtension();
                if (!copy($path, $plain)) {
                    return null;
                }

                $path = $plain;
            }

            $task = new ImageCropScaleMaskTask(
                new ProcessedFile($file, ProcessedFile::CONTEXT_IMAGECROPSCALEMASK, $configuration),
                $configuration,
            );
            $this->functionsThatWriteTo($folder, (string) ($configuration['additionalParameters'] ?? ''))
                ->resize($path, $task->getTargetFileExtension(), '', '', '', $configuration);

            foreach (scandir($folder) ?: [] as $name) {
                if (pathinfo($name, PATHINFO_FILENAME) === 'image') {
                    return file_get_contents($folder . '/' . $name) ?: null;
                }
            }

            return null;
        } finally {
            // Whatever is in there: ImageMagick writes a file for each frame of an
            // animation when GFX/processor_allowFrameSelection is off.
            GeneralUtility::rmdir($folder, true);
        }
    }

    private function functionsThatWriteTo(string $folder, string $parameters): GraphicalFunctions
    {
        return new class ($folder, $parameters) extends GraphicalFunctions {
            public function __construct(private readonly string $folder, string $parameters)
            {
                parent::__construct();
                // An image that core made of the same file must not be taken for ours.
                $this->dontCheckForExistingTempFile = true;
                // As an argument of resize() they would replace core's own ones, which
                // hold the sharpening of GFX/processor_effects. Without the selection of
                // a frame -flatten would lay all frames of an animation on each other.
                if ($parameters !== '' && $this->addFrameSelection) {
                    $this->cmds = array_map(static fn (string $own): string => $own . ' ' . $parameters, $this->cmds);
                }
            }

            /**
             * @param string $input
             * @param string $output the public file that core has in mind
             * @param string $params
             * @param int    $frame
             */
            public function imageMagickExec($input, $output, $params, $frame = 0): string
            {
                // Core names string alone, but the call returns false when the program cannot run.
                return (string) parent::imageMagickExec($input, $this->folder . '/image.' . pathinfo($output, PATHINFO_EXTENSION), $params, $frame);
            }
        };
    }
}
