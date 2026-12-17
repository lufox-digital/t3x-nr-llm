<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Provider\CircuitBreaker;

use Netresearch\NrLlm\Domain\Model\Provider;

/**
 * The circuit a provider record belongs to (ADR-336).
 *
 * @internal
 */
final class CircuitKey
{
    /**
     * The adapter type alone for an empty endpoint and for the default one of
     * a built-in type, else the type with a hash of the endpoint: an operator can put a credential into the
     * URL, and the key reaches the log.
     */
    public static function of(Provider $provider): string
    {
        $type     = $provider->getAdapterType();
        $endpoint = self::endpoint($provider);
        if ($endpoint === self::normalize(Provider::getDefaultEndpointForAdapter($type))) {
            return $type;
        }

        return $type . '@' . substr(hash('sha256', $endpoint), 0, 12);
    }

    private static function endpoint(Provider $provider): string
    {
        // The options JSON is merged over the columns when the adapter is built.
        $override = $provider->getOptionsObject()->extra['baseUrl'] ?? null;

        return self::normalize(is_string($override) ? $override : $provider->getEffectiveEndpointUrl());
    }

    private static function normalize(string $endpoint): string
    {
        return rtrim($endpoint, '/');
    }
}
