.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _changelog:

=========
Changelog
=========

This page summarizes the latest release. The development branch also includes
unreleased changes: inspect the `pending changelog fragments
<https://github.com/netresearch/t3x-nr-llm/tree/main/changelog.d>`__ before
assuming a behavior is available in a tagged package.

The `complete changelog
<https://github.com/netresearch/t3x-nr-llm/blob/main/CHANGELOG.md>`__ is the
canonical release ledger. The manual's older highlights are selective and
may omit intermediate versions.

During 0.x, only a release that raises the middle number (0.N → 0.N+1) may
break, and it says what to change in an entry marked BREAKING; features and
fixes ship as 0.N.y releases (:ref:`api-stability`). Review migration notes
before upgrading.

.. toctree::
   :maxdepth: 1

   Changelog/Index

.. _version-0-55-3:

Version 0.55.3 (2026-12-12)
===========================

Vision, embeddings and document analysis run on the configuration a call
names, and the extension carries the Lufox brand. Read the upgrading notes in
:file:`CHANGELOG.md` before updating.

- **Upgrade wizard:** run "Clear the model of LLM configurations in criteria
  mode" (``nrLlm_clearCriteriaModeModelUid``). A configuration in criteria
  mode no longer keeps the model it had in fixed mode (ADR-333).
- **Vision and embeddings:** without a pinned provider, ``vision()`` and
  ``embed()`` run on the adapter and the API key of the default
  configuration's provider record, as ``chat()`` does. Anthropic, Azure
  OpenAI and OpenAI-compatible providers work there now.
- **Sites:** vision calls and rasterized PDF pages run on the configuration
  the call's site names (ADR-334).
- **Claude sampling:** a Claude model record measures whether its endpoint
  accepts ``temperature`` (ADR-330).
- **Lufox:** icons, logos, the landing page and the manual use the Lufox
  colours and logo.

Details in the repository :file:`CHANGELOG.md`.
