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

.. _administration-proposal-preview-extensions:

Other extensions see the text before the approval
=================================================

Other extensions that react to a saved record, for example an automatic
translation, get the proposed text already when it is stored, before anybody has
approved it. An extension of this kind can send the text to an external service
at that moment. Read the list of registered hooks in the Configuration module of
EXT:lowlevel before you name a workspace.

.. _administration-proposal-preview-mails:

Mails of the workspace
======================

TYPO3 sends no mail about a proposal: not when it is stored, not when it is
discarded, and not when its publication is taken back or stays. TYPO3 13.4 and
14.3 send a mail about a change of the stage only to the recipients that the
command names. This extension names none, whatever the notification settings of
the workspace say. Whoever wants to know about a published proposal finds it in
the history of the record and in the run.

.. _administration-proposal-preview-purge:

When a stored proposal cannot be discarded
==========================================

``nrllm:privacy:purge`` discards the stored proposal of a run and then deletes the
run. Discarding can fail, for example because the workspace was deleted, because
the encryption key of the installation changed, or because an extension refuses.
The texts of the run are deleted at the deadline all the same:
messages, steps, arguments of the tool calls, previews and answers.

What stays is one row without any text. It names the workspace, the record and
the versions. The command lists it as a warning each time it runs, and discards
the versions as soon as that is possible. The versions themselves hold the
proposed text. Remove them in the Workspaces module if the warning comes back.
The next run of the command then removes the row.

If the note about the versions cannot be read, the run is deleted completely, and
the command says so once. Look for versions that nobody needs in the workspace
for proposals then.

.. _administration-proposal-preview-update:

Updates while a proposal waits
==============================

An update that adds a column to a table does not stop a waiting proposal. The
approval publishes exactly what was shown. If somebody used the new column in
the record since, the approver sees the card again.

One edit is not noticed: if a person changes the stored version itself, and only
by setting a new column to an empty value or to 0, this edit is lost when the
proposal is discarded. It is never published without being shown.

After a change of the encryption key, a waiting proposal cannot be compared with
what was shown. The approver sees the card again, without a preview. The versions
stay in the workspace until somebody removes them there.
