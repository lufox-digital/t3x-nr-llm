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

.. _version-0-55-5:

Version 0.55.5 (2026-12-17)
===========================

Another extension can add an adapter type of its own, and a service that is
down no longer blocks other services of the same adapter type.

- **Adapter types of other extensions:** add ``adapter_type`` to the
  ``nr_llm.provider`` tag of an adapter, and the provider form offers the type
  (:ref:`developer-provider-registration-adapter-type`).
- **Stable base classes:** the public and abstract methods of
  :php:`AbstractProvider` and :php:`AbstractDecisionProvider` are covered by
  the API promise (:ref:`adr-337`).
- **Circuit breaker:** each endpoint has its own circuit (:ref:`adr-336`). The
  analytics module lists the circuits of the provider records, not those of
  calls that pin a provider and name no configuration.
- **Usage in the provider list:** calls are booked under the adapter type of
  the provider record. Rows written before the update keep their old name.

Details in the repository :file:`CHANGELOG.md`.
