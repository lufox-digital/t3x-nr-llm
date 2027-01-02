.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _administration-proposal-preview-setup:

====================================
Set up the preview, from start to end
====================================

In the chat, the assistant proposes a change, and a card asks for your approval.
With this preview the card also has a link: it opens the page as it will look
after the approval. Visitors see nothing of it until somebody approves.

For that, TYPO3 has to store the change before anybody has approved it. It goes
into a workspace, which is TYPO3's place for changes that are not live yet. This
page leads from an installation without that workspace to the first preview. You
need an administrator account and a working chat (extension ``nr_mcp_agent``).

.. warning::

   Other extensions that react to a saved record, for example an automatic
   translation, get the proposed text already when it is stored, **before the
   approval**, and can send it to an external service. Read
   :ref:`administration-proposal-preview-extensions` first, and decide whether
   that is acceptable for your site.

.. _administration-proposal-preview-setup-workspace:

1. Create a workspace for proposals
===================================

#. Install the system extension ``workspaces`` if the backend has no
   :guilabel:`Workspaces` module, and update the database.
#. Open :guilabel:`Content > Records` (TYPO3 13.4: :guilabel:`Web > List`) and
   click the topmost entry of the page tree, which has the name of the site.
#. Create a new record of the type :guilabel:`Workspace`. Give it a title that
   explains itself, for example *Proposals from the chat*. Use it for nothing
   else.
#. Under :guilabel:`Members`, add everybody who uses the chat, or their backend
   groups. Only members get a preview.
#. On the tab :guilabel:`Publishing / Access`, switch on
   :guilabel:`Publish only content in publish stage`. Without it, somebody could
   publish a proposal together with other changes, and nothing is stored.
#. Leave :guilabel:`Restrict publishing to workspace owners` off, and add no
   stages of your own. With either of them only the owners get a preview.
#. Save. Then rest the pointer on the icon of the new record in the list. It
   shows the number of the workspace, for example ``id=3``.

.. _administration-proposal-preview-setup-rights:

2. Check the rights of the members
==================================

An approval publishes the change in the name of the person who asked for it.
This person needs the right :guilabel:`Edit Live (Online)`, which is one of the
workspace permissions of a backend user and of a backend group. Administrators
have it. A member without it still gets the card, but no preview.

.. _administration-proposal-preview-setup-name:

3. Name the workspace
=====================

#. Open :guilabel:`System > Settings` (TYPO3 13.4:
   :guilabel:`Admin Tools > Settings`), then
   :guilabel:`Extension Configuration`, then ``nr_llm`` and the tab
   :guilabel:`tools`.
#. Enter the number in the field :guilabel:`Workspace for proposals` and save.

.. _administration-proposal-preview-setup-check:

4. Check whether it works
=========================

Open :guilabel:`AI > Operation > Tools`. The box
:guilabel:`Preview of proposed changes` is green and names your workspace. A
yellow box says what is missing and what to do, for example that no workspace has
this number. Without a box the preview is off.

On the same page, make sure that the tools ``update_content_element`` and
``update_page_metadata`` are enabled. They are off in a new installation.

.. _administration-proposal-preview-setup-first:

5. See the first preview
========================

#. Work in the live workspace, not in the workspace for proposals.
#. Open the chat and ask for a small change, for example: *Change the heading of
   the first text on the page Contact to "How to reach us".*
#. The card appears. Click :guilabel:`Open the preview of "Contact" with the
   proposed change`. A new window shows the page with the new heading.
#. Open the same page in a browser where nobody is signed in. It still has the
   old heading.
#. Approve or cancel on the card. After the approval visitors see the new
   heading. After a refusal nothing is left in the workspace. The refused text
   stays in the history and the log of TYPO3, for people with access to them.

If the card has no link, it says why.

.. _administration-proposal-preview-setup-limits:

What has no preview
===================

- **Other kinds of changes.** Only changes to the fields of an existing page or
  content element have a preview. A new page or element, a move, a deletion, a
  file or a redirect has none. The card then says that there is no preview for
  this kind of change.
- **Several changes at once**, and a second change on a page where another one
  still waits.
- **Chats that work in a workspace.** There, the approval keeps the change in
  that workspace, where you can look at it.
- **Runs with an assignment scope** (:ref:`assignment-scope`).
- **Some records**: one with child records of another extension, such as the
  items of an accordion, and one whose translation takes over a value or no
  longer matches the original.
- **Parts of the page**: scripts, web fonts and everything from other hosts, see
  :ref:`administration-proposal-preview-blocked`.

Without a preview the card and the approval work as they do when it is off.

.. _administration-proposal-preview-setup-off:

Switch it off
=============

Enter ``0`` in the field :guilabel:`Workspace for proposals` and save. From then
on nothing new is stored. Nothing happens to changes that already wait:

- Their cards keep the link, and the preview stays protected.
- An approval publishes the stored change, a refusal discards it.

The same holds when you name another workspace. Keep the old workspace and the
extension ``workspaces`` until no card waits any more. If you delete the
workspace earlier, an approval changes nothing, and the stored change stays in the
database until :ref:`somebody removes it <administration-proposal-preview-purge>`.
