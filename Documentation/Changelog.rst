.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _changelog:

=========
Changelog
=========

This page summarizes the latest release. The development branch also includes
unreleased changes: inspect the `pending changelog fragments
<https://github.com/lufox-digital/t3x-nr-llm/tree/main/changelog.d>`__ before
assuming a behavior is available in a tagged package.

The `complete changelog
<https://github.com/lufox-digital/t3x-nr-llm/blob/main/CHANGELOG.md>`__ is the
canonical release ledger. The manual's older highlights are selective and
may omit intermediate versions.

During 0.x, only a release that raises the middle number (0.N → 0.N+1) may
break, and it says what to change in an entry marked BREAKING; features and
fixes ship as 0.N.y releases (:ref:`api-stability`). Review migration notes
before upgrading.

.. toctree::
   :maxdepth: 1

   Changelog/Index

.. _version-0-56-0:

Version 0.56.0 (2026-12-31)
===========================

Run the database update directly after the code update
(``vendor/bin/typo3 extension:setup``), and restart the workers.

- **BREAKING, used-up credit at OpenRouter:** it is a
  ``ProviderCreditExhaustedException``. Code that catches
  ``ProviderConfigurationException`` for it has to catch the new class. HTTP 402
  while running requests hold the budget is a ``ProviderRateLimitException``, the
  parent class (:ref:`adr-339`).
- **Fallback configuration:** it now answers when the credit or a spending limit
  at a provider is used up. Check that the provider of the fallback
  configuration may receive the data.
- **Used-up credit** is told apart from too many requests. The table of provider
  health in the :guilabel:`Analytics` module names the configurations.
- **Image analysis:** the temperature of the ``VisionOptions`` is sent, so texts
  can differ from before. ``VisionResponse`` tells whether an answer was cut at
  the token limit.
- **Deleting a page with an assistant:** the approval card names the redirects
  that lose their target (:ref:`adr-340`).
- **Dependent extensions** have to allow 0.56, because a constraint such as
  ``^0.55`` does not include it.

Details in the repository :file:`CHANGELOG.md`.
