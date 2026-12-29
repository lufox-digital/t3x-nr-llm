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

.. _version-0-55-7:

Version 0.55.7 (2026-12-29)
===========================

The scaled copy of an image that an editor action sends to a model is not kept
any more.

- **Copies of earlier versions:** they stay in the folder for processed files
  of the storage, normally :file:`fileadmin/_processed_/`, until the original is
  replaced or deleted. This matters when the web server blocks a folder with
  originals. The copies cannot be told apart from other scaled images with
  certainty.
- **To remove them now:** remove all scaled images of the storage, with
  :guilabel:`Remove Temporary Assets` in the :guilabel:`Maintenance` module or
  with :bash:`vendor/bin/typo3 cleanup:localprocessedfiles --all` from
  ``typo3/cms-lowlevel``. Run the command with ``--dry-run`` first. Clear all
  caches afterwards, because cached pages still name the old files. TYPO3 makes
  a scaled image again when it is needed (:ref:`adr-338`).
- **Transparent images:** an image over 512 KiB that becomes a JPEG for the
  model gets a white background. It often got a black one. The background stays
  as TYPO3 makes it when ``GFX/processor_allowFrameSelection`` is off.
- **Which image a model receives:** the manual and the setting
  ``vision.maxImageEdge`` now describe it.

Details in the repository :file:`CHANGELOG.md`.
