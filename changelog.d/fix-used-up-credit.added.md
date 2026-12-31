- `ProviderCreditExhaustedException` for used-up credit and spending limits, a
  child of `ProviderRateLimitException`. Both have `reason()` with a code for
  programs, and `ProviderRateLimitException` has `retryAfter`, the seconds the
  provider names. `TelemetrySignals` has `failureReason` and
  `recordFailureReason()`. The result of
  `ProviderAdapterRegistryInterface::testProviderConnection()` can hold the
  code in `reason` (ADR-339).
