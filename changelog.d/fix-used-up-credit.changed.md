- **BREAKING: used-up credit at OpenRouter is a `ProviderCreditExhaustedException`
  and no longer a `ProviderConfigurationException`.** This is its answer with
  HTTP 402. Code that catches `ProviderConfigurationException` for it has to
  catch `ProviderCreditExhaustedException`. OpenRouter also answers with HTTP 402
  while running requests hold the budget. That is a `ProviderRateLimitException`,
  so a catch of this parent class covers both (ADR-339).
- **A fallback configuration answers when the credit or a spending limit at a
  provider is used up.** Before, the call failed at OpenRouter, Claude, Gemini,
  Mistral, Ollama and Groq; at OpenAI the fallback answered already. The request
  goes to the provider of the fallback configuration, so check that this provider
  may receive the data (ADR-339).
