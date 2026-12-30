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

.. _version-0-55-8:

Version 0.55.8 (2026-12-30)
===========================

Two access rules of a configuration are stricter. Check both after the update
when users who are no administrators work with AI tasks or configurations.

- **Allowed groups:** the allowed groups of a configuration also decide who
  sees and runs its tasks in the :guilabel:`AI Tasks` module. When an editor
  misses a task, add the group of the editor under
  :guilabel:`Allowed Backend Groups` of the configuration, or give the task a
  configuration without groups.
- **Governance fields:** a backend group needs a grant under
  :guilabel:`Allowed fields` to change the daily limits, the allowed groups,
  tool groups and guardrails, the excluded tools, the data class of the system
  prompt, the second approver, the draft workspace and the assignment scope of
  a configuration. The same holds for the data class of a prompt snippet
  (:ref:`adr-169`).
- **Copies:** a copy of a configuration, a prompt snippet or a task is refused
  when it would lose a value in a field that the user may not set. The one
  exception is the mark that lets a snippet stand in the system message of a
  caller: the copy is created without it.
- **Administrators** are not affected by these three changes.
- **Installation:** the README, the manual and the description of the extension
  say that nr_llm needs a Composer-based TYPO3 installation.

Details in the repository :file:`CHANGELOG.md`.
