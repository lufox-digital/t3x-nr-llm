<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Service\Tool\Vision;

/**
 * Cuts an image file down to the parts that draw the image (ADR-338).
 *
 * What a photo carries besides, such as the GPS position, the time, the author
 * or a preview, is no part of the result. The parts to keep are listed, not the
 * ones to remove: a kind of metadata this class does not know is left out too.
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
final readonly class ImagePixels
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const PNG_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    private const JPEG_START = "\xFF\xD8";

    private const JPEG_END = "\xFF\xD9";

    private const JPEG_SCAN = 0xDA;

    /**
     * The bytes of a PNG or JPEG file without anything that does not draw the
     * image, or null for every other format.
     */
    public static function of(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, self::PNG_SIGNATURE) => self::png($bytes),
            str_starts_with($bytes, self::JPEG_START)    => self::jpeg($bytes),
            default                                      => null,
        };
    }

    /**
     * A PNG is a list of chunks: four bytes with the length of the data, four
     * with the name, the data, and four with a checksum.
     */
    private static function png(string $bytes): string
    {
        $pixels = self::PNG_SIGNATURE;
        $offset = strlen($pixels);
        do {
            $length = 12 + self::number(substr($bytes, $offset, 4));
            $name   = substr($bytes, $offset + 4, 4);
            if (in_array($name, self::PNG_CHUNKS, true)) {
                $pixels .= substr($bytes, $offset, $length);
            }

            $offset += $length;
        } while ($name !== 'IEND' && $offset < strlen($bytes));

        return $pixels;
    }

    /**
     * A JPEG is a list of segments: FF, a byte with the kind, two bytes with
     * the length, and the data. The pixels follow a scan segment and have no
     * length. They end at the next FF that starts a segment: FF 00 is a value
     * among the pixels, and FF D0 to FF D7 are marks between them.
     */
    private static function jpeg(string $bytes): ?string
    {
        $pixels  = self::JPEG_START;
        $offset  = strlen($pixels);
        $hasScan = false;
        while (substr($bytes, $offset, 1) === "\xFF") {
            $kind = ord(substr($bytes, $offset + 1, 1));
            if ($kind === 0xFF) {
                // A segment may have any number of FF in front of it.
                ++$offset;

                continue;
            }

            if (str_starts_with(substr($bytes, $offset, 2), self::JPEG_END)) {
                break;
            }

            $end = $offset + 2 + max(2, self::number(substr($bytes, $offset + 2, 2)));
            if ($kind === self::JPEG_SCAN) {
                $hasScan = true;
                $end     = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, min($end, strlen($bytes))) === 1
                    ? $next[0][1]
                    : strlen($bytes);
            }

            if (self::drawsJpeg($kind, substr($bytes, $offset + 4, 5))) {
                $pixels .= substr($bytes, $offset, $end - $offset);
            }

            $offset = $end;
        }

        return $hasScan ? $pixels . self::JPEG_END : null;
    }

    /**
     * Frame, tables and scans, plus the segment of Adobe that says how the
     * colours are stored: without it a CMYK image has inverted colours.
     */
    private static function drawsJpeg(int $kind, string $data): bool
    {
        return ($kind >= 0xC0 && $kind <= 0xCF)
            || in_array($kind, [self::JPEG_SCAN, 0xDB, 0xDC, 0xDD], true)
            || ($kind === 0xEE && $data === 'Adobe');
    }

    private static function number(string $bytes): int
    {
        return (int) hexdec(bin2hex($bytes));
    }
}
