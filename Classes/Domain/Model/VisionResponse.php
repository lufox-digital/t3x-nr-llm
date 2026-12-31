<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Domain\Model;

/**
 * Response object for vision/image analysis requests.
 *
 * @api
 */
final readonly class VisionResponse
{
    /**
     * @param array<int, array<string, mixed>>|null $detectedObjects
     * @param array<string, mixed>|null             $metadata
     * @param string|null                           $finishReason    same values as in CompletionResponse;
     *                                                               `null` when the provider reported none
     */
    public function __construct(
        public string $description,
        public string $model,
        public UsageStatistics $usage,
        public string $provider = '',
        public ?float $confidence = null,
        public ?array $detectedObjects = null,
        public ?array $metadata = null,
        public ?string $finishReason = null,
    ) {}

    /**
     * Get the analysis text.
     */
    public function getText(): string
    {
        return $this->description;
    }

    /**
     * Alias for description property.
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Check if confidence score meets threshold.
     */
    public function meetsConfidence(float $threshold): bool
    {
        return $this->confidence !== null && $this->confidence >= $threshold;
    }

    /**
     * Check if the analysis was truncated due to length.
     */
    public function wasTruncated(): bool
    {
        return $this->finishReason === 'length';
    }

    /**
     * Check if content was filtered.
     */
    public function wasFiltered(): bool
    {
        return $this->finishReason === 'content_filter';
    }

    /**
     * Check if the analysis finished normally. False as well when the
     * provider reported no finish reason.
     */
    public function isComplete(): bool
    {
        return $this->finishReason === 'stop';
    }
}
