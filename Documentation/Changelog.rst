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

.. _version-0-55-4:

Version 0.55.4 (2026-12-16)
===========================

EXT:autotranslate 3.7 translates through nr-llm without a patch.

- **autotranslate:** :php:`AutotranslateProvider` implements the provider
  interface of autotranslate 3.7. An installation that set
  ``translatorClass`` for a patched autotranslate 3.6 has to set
  ``translationProviderClass`` when it updates autotranslate; without it
  autotranslate translates with DeepL
  (:ref:`administration-autotranslate`).
- **Add-record button:** the button next to a record select checks the page
  the new record is created on.

Details in the repository :file:`CHANGELOG.md`.
