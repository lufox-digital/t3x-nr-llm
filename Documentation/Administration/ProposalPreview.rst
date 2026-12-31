.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _administration-proposal-preview:

============================
Preview of a proposed change
============================

A run that waits for an approval can keep its proposed change as a version in a
workspace, so the approver sees the page with the change before it goes live
(:ref:`ADR-327 <adr-327>`). It is off as long as no workspace is named, and no
chat asks for it yet.

.. _administration-proposal-preview-mails:

Mails of the workspace
======================

TYPO3 sends no mail about a proposal: not when it is stored, not when it is
discarded, and not when its publication is taken back or stays. TYPO3 13.4 and
14.3 send a mail about a change of the stage only to the recipients that the
command names. This extension names none, whatever the notification settings of
the workspace say. Whoever wants to know about a published proposal finds it in
the history of the record and in the run.
