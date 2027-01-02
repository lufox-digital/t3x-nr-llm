.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _administration-proposal-preview:

============================
Preview of a proposed change
============================

A run that waits for an approval can keep its proposed change as a version in a
workspace, so the approver sees the page with the change before it goes live
(:ref:`ADR-327 <adr-327>`). It is off until an administrator names a workspace:
:ref:`administration-proposal-preview-setup` leads through the steps. This page
explains how the preview behaves.

.. _administration-proposal-preview-access:

Who can open the preview
========================

The card in the approvals inbox links to the page. Three things are needed on
every request, so passing the address on gives nobody access:

- a backend session in the same browser,
- the right to decide about the run and to read the page of the change,
- membership in the workspace for proposals.

The address works as long as the run waits and nobody changed the record or the
stored proposal. In every other case the same short page appears, which asks the
person to sign in and to open the preview again from the approval.

.. _administration-proposal-preview-domain:

A site on another domain
========================

The browser sends the backend session only to the domain where the person signed
in. If the site has another domain than the backend, the card says so before the
click, and the person signs in to the backend on that domain first. A common
:php:`$GLOBALS['TYPO3_CONF_VARS']['BE']['cookieDomain']` for both makes that
unnecessary.

.. _administration-proposal-preview-blocked:

What the preview does not show
==============================

The page holds text that a model wrote and nobody has approved. The browser
therefore runs no script on it, loads nothing from other hosts and treats the
page as one of an unknown site. Sliders stand still, forms do not submit, and
maps and videos from other hosts are missing. Web fonts are missing too, also
those of the site itself: the text appears in a standard font. The live page is
not affected.

A page that is only for a group of website users has no preview: TYPO3 answers
that there is no such page.

.. _administration-proposal-preview-caches:

Caches in front of TYPO3
========================

TYPO3 answers with ``Cache-Control: no-store``, and the preview leaves nothing
in the caches that visitors read. A proxy or a content delivery network must
keep to that header. It must also not drop the parameter ``tx_nrllm_proposal``
from the address, or the approver gets the live page from its cache and sees no
change.

Only the caches of TYPO3 are tested. An extension with a cache of its own that
does not know the workspace can show the proposal to visitors after a preview.

A plugin that prints its output and ends the request itself gets the protection
too. If it also sends a cache header of its own, that header counts, and a proxy
can keep the page. The browser still runs no script.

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
