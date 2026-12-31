- **BREAKING: used-up credit at OpenRouter is a `ProviderCreditExhaustedException`
  and no longer a `ProviderConfigurationException`.** This is its answer with
  HTTP 402. Code that catches `ProviderConfigurationException` for it has to
  catch `ProviderCreditExhaustedException`. A fallback configuration now answers
  in this case (ADR-339).
