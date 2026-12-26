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

.. _version-0-55-6:

Version 0.55.6 (2026-12-24)
===========================

A frontend request that is not addressed to the A2A server no longer loads its
services.

- **A2A server:** the frontend middleware builds the A2A and agent services
  only for a request to the A2A endpoint, the agent card, a file download or
  the push endpoint. Before, every frontend request built them, also with the
  A2A server switched off.

Details in the repository :file:`CHANGELOG.md`.
