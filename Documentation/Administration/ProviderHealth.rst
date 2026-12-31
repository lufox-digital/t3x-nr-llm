.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

===========================
Provider health diagnostics
===========================

..  _administration-analytics-health:

Provider health and circuits
============================

A table lists every provider that is either configured and active or named
by a run in the telemetry window, with its **health score**, the **number
of samples** the score is based on, the **window** those samples were taken
over, and the state of its **circuit breaker**.

The health score is keyed by **adapter type**, not by provider record: two
provider records on the same adapter share one row and one score.

A circuit belongs to an **endpoint** (:ref:`adr-336`). Records on the same
endpoint share one circuit, because it is the service that is unhealthy, not
the record. Records of one adapter type on different endpoints have a circuit
each. The row then lists every circuit with the names of its records. An
inactive record is listed only while its circuit holds failures, because a
configuration can still call it.

..  note::
    **Direct calls with a pinned provider are not in this table.**
    :php:`chat()`, :php:`complete()`, :php:`embed()` and their siblings
    called with a ``provider`` option skip the default configuration
    entirely and run against a transient one carrying no model. Such a run
    records no provider in the telemetry log, and its circuit is kept
    under the call's own identifier (``ad-hoc:chat:openai``, one per
    operation) rather than under ``openai``. An ``openai`` row here
    therefore reports the circuits of the configuration-backed calls only;
    a circuit opened for direct pinned calls is not shown anywhere on this
    page. Route traffic through a configuration if you need it covered.

..  list-table::
    :header-rows: 1
    :widths: 25 75

    * - Column
      - Meaning
    * - Score
      - A single 0.00–1.00 number combining success rate and mean
        latency, success rate weighted four times as heavily (see
        :ref:`adr-063`). Higher is healthier.
    * - Samples in window
      - How many runs the score was computed from. Read it before the
        score: 0.90 over two calls and 0.90 over two thousand are
        different statements.
    * - Success rate
      - Share of runs the provider served **itself**. A run a fallback
        rescued counts as a failure of the requested provider.
    * - Avg latency
      - Mean end-to-end time of the self-served runs. A provider whose runs
        in the window were **all** rescued by a fallback has no self-served
        run to measure: the cell says the latency was not measured instead
        of showing ``0 ms``. Its score and success rate are real — the
        first attempt did lose.
    * - Circuit
      - ``closed`` (normal), ``open`` (failing fast for the cooldown) or
        ``half-open`` (cooldown elapsed, one probe due), plus the current
        consecutive-failure streak.

..  _administration-provider-limits:

Used-up credit and too many requests
====================================

Below the name of a provider the table shows which configurations a limit
stopped (:ref:`adr-339`):

-   **Credit used up** names the configurations whose account has no credit
    left or reached a spending limit. Top up the account or raise the limit at
    the provider. nr_llm does not repeat such a call. Images, speech and
    translation call without a configuration, so the entry names none for them.
-   **Too many requests** passes by itself. Ask the provider for a higher limit
    when it happens often.

The entry ends with the next call that the configuration answers itself. A call
that a budget, an open circuit or a timeout stopped does not end it, and neither
does the answer of a fallback. Without an own answer, used-up credit is shown for
a week, too many requests for the telemetry window. A configuration that was only called as a fallback is not shown here;
the log names it. The log holds one of two codes, ``insufficient_quota`` or
``rate_limit_exceeded``, for every provider, so a script can search for them.

The range of the table
======================

Unlike the rest of this module the table ignores the date range selected
above. Scores come from a rolling telemetry window (15 minutes by
default, named on the page) and circuit state is live cache state — neither
can be re-cut to a 90-day report period.

..  important::
    **A score only changes something when you switched it on.**
    :guilabel:`Health-Aware Fallback Reorder` (``health.reorderFallback``
    in the extension configuration) is **off by default**. While it is
    off, the scores are diagnostic only: the fallback chain keeps the
    order you configured. The page states which of the two positions the
    switch is in, above the table. The circuit breaker
    (``circuitBreaker.enabled``) is on by default, and the page says so
    when it is not.

A provider with no telemetry in the window shows **no data** — not a score
of zero. It was not called; that is not the same as failing.
