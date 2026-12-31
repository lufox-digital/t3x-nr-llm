.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-339:

===============================================
ADR-339: Used-up credit has a reason of its own
===============================================

:Status: Accepted
:Date: 2026-12-31
:Amends: :ref:`ADR-080 <adr-080>` (exceptions of an adapter),
         :ref:`ADR-095 <adr-095>` (classes of failure)
:Authors: Lufox Digital GmbH

Context
=======

OpenAI answers HTTP 429 in two cases: the account sends too many requests, or
its credit is used up. nr_llm made one exception of both. The first case ends
by waiting, the second only when somebody tops up the account. The person at
the screen, the administrator and the log could not tell which one it was.

Other providers have the same pair with other signs: HTTP 402, another status,
or a code in a field.

Decision
========

**A class of its own, below the one for rate limits.**
:php:`ProviderCreditExhaustedException` extends
:php:`ProviderRateLimitException` and keeps the HTTP status of the provider. A
catch of the parent, and ``getCode() === 429`` where the provider sends a 429,
work as before.

**One table holds the signs of each provider.** :php:`UsedUpCredit` lists HTTP
status and codes with the page that documents them. It reads fields for
programs, never the sentence for people. What a provider does not document
stays what its status says.

.. list-table::
   :header-rows: 1
   :widths: 22 78

   * - Provider
     - Used-up credit
   * - OpenAI, also images, speech and transcription
     - 429 with ``insufficient_quota``, ``credit_balance_exhausted`` or one of
       the four codes for a spending or usage limit
   * - Claude
     - 402, and 429 with ``enforced_spend_limit_reached``
   * - Gemini, Mistral, Ollama
     - 402
   * - Groq
     - 400 with ``blocked_api_access``
   * - OpenRouter
     - 402, and 403 with the source of a budget or key limit. A 402 for a
       budget that running requests hold is a rate limit.
   * - DeepL
     - 456
   * - Azure OpenAI, FAL, TypeSafe, decision sidecar
     - Nothing is documented.

**What happens next depends on the reason.**

.. list-table::
   :header-rows: 1
   :widths: 40 30 30

   * -
     - Too many requests
     - Used-up credit
   * - The adapter sends the request again
     - After the time the provider names, 10 seconds in all at most
     - Never
   * - Another configuration of the fallback chain answers
     - Yes
     - Yes
   * - The circuit of the endpoint counts it
     - Yes
     - No
   * - A queued run is tried again
     - Yes, not before the named time, 10 minutes at most
     - No

**One configuration that can work later is enough for a queued run.** The
failure of a fallback chain holds one failure for each configuration. The run
goes back to the queue when one of them can work later, whatever the others
say and wherever it stands in the chain. It waits for the shortest time that a
provider names, not less than the usual step of the queue and not more than 10
minutes. The number of repeats is the same as for every run. Only a chain in
which nothing can work later ends at once.

The circuit belongs to an endpoint (:ref:`ADR-336 <adr-336>`), which several
accounts share. One empty account must not close it for the others.

**The reason is a code everywhere a program reads it.** The log line and the
column ``error_reason`` of the telemetry hold ``insufficient_quota`` or
``rate_limit_exceeded``, whatever the provider calls it, and no text of the
provider. The telemetry names what stopped the configuration that was asked
for, also when another one answered.

**Two people read two texts.** A person who works with a text reads that an
administrator has to act, without an amount, an account or a text of the
provider. An administrator who tests a provider, a model or a configuration
reads what to do: top up the account or raise the limit. The table of provider
health names a configuration until it answers a call itself. Without such an
answer, used-up credit stays there for a week, because it does not end by itself.

Consequences
============

- ●● The log, the telemetry and the module say whether waiting helps.
- ● A short rate limit no longer reaches the person.
- ● A run in the queue no longer spends its attempts on an empty account when
  nothing else can answer.
- ◐ A repeated run of a mixed chain calls the empty account again before
  another configuration answers.
- ◐ A request can take up to 10 seconds longer.
- ◐ The module reads the telemetry. It shows nothing when that is switched off,
  and no used-up credit of a configuration that was only called as a fallback.
  Both are in the log.
- ✕ OpenRouter's 402 was a :php:`ProviderConfigurationException`. Code that
  catches that class for it has to catch the new one.

Alternatives considered
=======================

**A field on the existing exception.** Rejected: every place that decides on a
retry would have to know the field, and one that forgets it repeats the request.

**A read of the sentence for people.** Rejected: providers change it without
notice. Claude names a spending limit of the account's own only there, with
HTTP 400, so that case stays an ordinary refusal.
