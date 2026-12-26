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

    /** The chunks of a fixed length: more bytes in them draw nothing. */
    private const PNG_LENGTHS = ['IHDR' => 13, 'IEND' => 0];

    private const JPEG_START = "\xFF\xD8";

    private const JPEG_END = "\xFF\xD9";

    private const JPEG_SCAN = 0xDA;

    private const JPEG_ADOBE = 0xEE;

    /**
     * The bytes of a PNG or JPEG file without anything that does not draw the
     * image, or null for every other format, for a PNG with a broken structure
     * and for a JPEG without pixels.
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
     * with the name, the data, and four with a checksum. A file that breaks this
     * order is refused: its bytes cannot be told apart.
     */
    private static function png(string $bytes): ?string
    {
        $pixels  = self::PNG_SIGNATURE;
        $offset  = strlen($pixels);
        $hasData = false;
        while ($offset + 12 <= strlen($bytes)) {
            $length = self::number(substr($bytes, $offset, 4));
            $name   = substr($bytes, $offset + 4, 4);
            $end    = $offset + 12 + $length;
            if ($length !== (self::PNG_LENGTHS[$name] ?? $length) || ($pixels === self::PNG_SIGNATURE && $name !== 'IHDR')) {
                return null;
            }

            if (in_array($name, self::PNG_CHUNKS, true)) {
                $pixels .= substr($bytes, $offset, $end - $offset);
            }

            $hasData = $hasData || $name === 'IDAT';
            if ($name === 'IEND') {
                return $hasData ? $pixels : null;
            }

            $offset = $end;
        }

        return null;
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
            // A segment may have any number of FF in front of it.
            $offset += strspn($bytes, "\xFF", $offset) - 1;
            $mark = substr($bytes, $offset, 2);
            if ($mark === "\xFF" || $mark === self::JPEG_END) {
                break;
            }

            $kind   = ord($mark[1]);
            $length = max(2, self::number(substr($bytes, $offset + 2, 2)));
            $end    = $offset + 2 + $length;
            if ($kind === self::JPEG_SCAN) {
                $hasScan = true;
                $end     = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, min($end, strlen($bytes))) === 1
                    ? $next[0][1]
                    : strlen($bytes);
            }

            if ($kind === self::JPEG_ADOBE && $length >= 14 && substr($bytes, $offset + 4, 5) === 'Adobe') {
                // It says how the colours are stored: without it a CMYK image has
                // inverted colours. Photoshop writes more behind these 12 bytes.
                $pixels .= "\xFF\xEE\x00\x0E" . substr($bytes, $offset + 4, 12);
            } elseif (self::drawsJpeg($kind)) {
                $pixels .= substr($bytes, $offset, $end - $offset);
            }

            $offset = $end;
        }

        return $hasScan ? $pixels . self::JPEG_END : null;
    }

    /**
     * Frame, tables and scans.
     */
    private static function drawsJpeg(int $kind): bool
    {
        return ($kind >= 0xC0 && $kind <= 0xCF)
            || in_array($kind, [self::JPEG_SCAN, 0xDB, 0xDC, 0xDD], true);
    }

    private static function number(string $bytes): int
    {
        return (int) hexdec(bin2hex($bytes));
    }
}
