- HTTP 402 of OpenRouter is a `ProviderCreditExhaustedException` and no longer a
  `ProviderConfigurationException`. A fallback configuration now answers in this
  case, and code that catches the old class for it has to catch the new one.
