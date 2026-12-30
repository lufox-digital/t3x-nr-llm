.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _adr-327:

=====================================================================
ADR-327: A proposal is stored as a workspace version before approval
=====================================================================

:Status: Proposed
:Date: 2026-11-24
:Authors: Netresearch DTT GmbH

.. _adr-327-summary:

Short version
=============

An approver sees the page with the proposed change before the change goes live.
The proposal is stored as a workspace version first, the card links to a preview
of that version, and the approval publishes exactly that version without running
the tool again. The product owner chose this on 2026-11-24.

The first stage covers field changes by ``update_content_element`` and
``update_page_metadata`` in live chats. It is off until an administrator names a
workspace for proposals. Four steps make it work from the card to the published
page, a fifth offers the setting (:ref:`build plan <adr-327-plan>`).

Showing the proposal without storing it was examined and is rejected: it wrote
the proposed page title into a cache that visitors read
(:ref:`alternatives <adr-327-alternatives>`).

Nothing of this is built. What this record says about TYPO3 and this extension
has its file, line and version in
``specs/evidence/adr-327-proposal-preview.md``, marked *read* or *measured*. The
measurements ran on TYPO3 13.4.42 and 14.3.14 with a throw-away prototype.

.. _adr-327-context:

Context
=======

**An approval runs the tool today.** :php:`ToolLoopService` suspends the run
before any call of the turn is executed (:ref:`ADR-134 <adr-134>`,
:ref:`ADR-141 <adr-141>`). On resume it makes the preview lines again, compares
them (:ref:`ADR-184 <adr-184>`) and executes the calls.

**A workspace holds one version per record.**
:php:`DataHandler::process_datamap()` changes an existing version in place.
Measured: two runs that change two fields of one element end in one version with
both changes.

**A workspace preview shows the whole workspace.** Measured: with two proposals
on one page the preview shows both, and publishing one makes only that one live.

**Publishing writes the whole row.** :php:`DataHandlerHook::version_swap()`
writes the version over the live row, apart from a few kept fields. Measured: a
live edit of another field, made after storing, is overwritten.

**Core decides who may publish.** :php:`WorkspacePublishGate::isGranted()` asks
for an administrator, an owner of the workspace, or a member with access to
live. A workspace can also allow publishing only from its publish stage.
Measured: with that option, the publication of the whole workspace, as the
Workspaces module and ``workspace:autopublish`` ask for it, leaves a new version
alone, even for an administrator. A member with access to live can move the
version to that stage and publish it.

**Core separates the caches by workspace.** The root line cache has the
workspace in its key, and a workspace preview fills neither the page cache nor,
on 14.3, ``stdWrap.cache``. Measured with database caches, empty and filled. The
exception is ``stdWrap.cache`` on 13.4.42.

**The proposal workspace is not the approver's workspace.** A frontend link
shows the workspace the backend user works in, so in a live chat it shows live.
Core's own preview link needs no login and opens the whole workspace, for 48
hours by default.

**A waiting run ends in more ways than a decision.** An ordinary chat leaves the
run waiting when its user writes on. ``nrllm:privacy:purge`` deletes waiting
runs after the retention window, 30 days by default.

.. _adr-327-settled:

Settled by the product owner on 2026-11-24
==========================================

- In a chat inside a workspace, the approval keeps the version there. Publishing
  is a separate act.
- A live chat stores the proposal in a workspace of its own that an
  administrator names. The approval publishes exactly the stored version and
  does not run the tool again.
- New elements stay hidden until a later stage decides.
- The first stage covers ``update_content_element`` and ``update_page_metadata``
  in live chats.

.. _adr-327-design:

Design
======

"Today's path" means: the card shows text, and the approval runs the tool.

**When a proposal is stored.** The run works in live and is not background work,
the turn holds exactly one call that needs approval, and that call is one of the
two tools. The named workspace exists and publishes only from its publish stage.
The run's user is a member and may publish from it. The workspace holds no
version on that page. All tables lie on one database connection. In every other
case the call takes today's path, and the card says why it has no preview.

**Storing.** When the run suspends, the same tool runs once in the proposal
workspace. If it reports a value that did not take, or if more than the one
version came into being, the versions are discarded and the call takes today's
path. Otherwise the run row keeps one new column: record, version, and a keyed
digest of each. The column is written before the version and completed after it,
so a crash between the two is found. It holds no text.

**Preview.** An address of our own shows the page in the proposal workspace, for
one request. :php:`BackendUserAuthentication::setTemporaryWorkspace()` lets only
members in; everybody else gets the live page (measured). The address names the
run and shows the workspace only while that run holds a stored version.

**Approval.** The run is claimed, gated and audited as today. Where today's code
calls the tool, it publishes instead: inside one transaction it compares both
digests, moves the version to the publish stage, publishes it as the run's user,
reads the whole live row back and compares it with the version. A difference
rolls everything back. The write fence, the audit step and the provenance event
of :ref:`ADR-187 <adr-187>` stay where they are.

**When a digest differs.** Nothing is published, and the card comes back with
the reason. If the live row changed, the version is discarded and the proposal
is stored anew. If a person changed the version, it stays, and the call takes
today's path.

**Discarding.** The version is discarded when the approver refuses, and whenever
the run settles, as the run's user (measured for a member). The service that
settles runs does this in one place. A refusal stands even when discarding
fails. ``nrllm:agent:reap-stale`` discards what a crash left: a stored version
whose run does not wait. ``nrllm:privacy:purge`` discards before it deletes a
waiting run. A version whose digest is not the stored one belongs to a person
and is kept.

**Caches.** After storing and after discarding a page, the cache entries tagged
with that page are flushed. Core's own flush does not reach all of them.
Measured: without it the preview's breadcrumb kept the old title after storing
and could show a discarded title later. The live page is rendered again once.

.. _adr-327-decisions:

Open points and recommendations
===============================

A preview that shows only this proposal
---------------------------------------

**Recommended: one waiting proposal per page.** The check runs before storing
and once more after it; if two runs collide, both take today's path. If the
version on the page belongs to an older waiting run of the same user, that one
is discarded, because a person who writes on instead of deciding wants the new
proposal. The older card then asks again. Cost: a colleague's waiting card
blocks previews for that page. Alternative: show one version only, which needs
the overlay of the rejected way.

Hooks that act before the approval
----------------------------------

**Recommended: name them in the manual, build nothing.** Core has no switch that
keeps foreign hooks out of one write. The Configuration module of EXT:lowlevel
lists the registered hooks, and the manual says to read that list before naming
a workspace. Cost: the risk is the administrator's to judge. Alternative: a list
the administrator confirms, which every extension update would switch off.

Publication by somebody else
----------------------------

**Recommended: require the workspace option that publishes only from the publish
stage.** Cost: one more setting for the administrator; storing stays off without
it. Alternative: a hook of our own that removes stored proposals from foreign
command maps (measured, works). It would stop only people who may edit the live
record anyway.

What the preview may load
-------------------------

**Recommended: no scripts, and nothing from other hosts.** The header is
``Content-Security-Policy: sandbox; default-src 'self' 'unsafe-inline' data:``,
with ``Cache-Control: no-store``. It is set on every frontend response that
shows the proposal workspace. Cost: sliders stand still, and web fonts and files
from other hosts are missing. Alternative: a setting with further hosts, added
when a site needs it.

Who opens the preview
---------------------

**Recommended: only a backend session of a member.** Cost: a second approver has
to be a member too, and there is no preview where the site has another host than
the backend and no cookie domain covers both. Alternative: core's preview link,
which anybody who gets it can open and which shows all waiting proposals.

What counts as a live change
----------------------------

**Recommended: every column of the live row** except ``tstamp``,
``SYS_LASTCHANGED``, the sort order and the version columns. Measured: a visitor
changes ``SYS_LASTCHANGED`` by opening the page. Cost: an unrelated edit of the
record also asks again. Alternative: only the fields of the call, which would
overwrite the unrelated edit.

How long a proposal waits
-------------------------

**Recommended: as long as its run, with no limit of its own.** Cost: up to 30
days by default. Alternative: a shorter limit, added when it turns out to be
needed.

Traces after a refusal
----------------------

**Recommended: leave the history and the log as core wrote them**, and say so in
the manual. Cost: refused text stays readable for people with access to the
history. Alternative: delete those rows, which removes the record of what the
model wrote.

.. _adr-327-attacker:

What an attacker gains, and what stops it
=========================================

The attacker controls text the model reads, a page, a file or an external
address, and has no login. Or the attacker is an editor of another part of the
site. The attacker wants the model to propose something.

Script in the preview
---------------------

:Today: Nothing unapproved is rendered. The card shows text.
:Change: The approver opens the proposal as a page, in the browser that holds
   the backend session. Core's templates escape script; a template of the site
   that prints a field raw does not (measured). Such a script could press the
   approval.
:Measure: ``sandbox`` in the header. Measured in Chromium: no script ran, and no
   request carried the backend cookie.
:Test: The header is there for the preview, for a member who works in that
   workspace and for a core preview link. A browser test with a raw heading that
   holds a script sees no request to the backend; without the header it fails.

Contact to a foreign host
-------------------------

:Today: The card loads nothing the proposal names.
:Change: An image with a foreign address passes core's rich text rules. The
   approver's browser would contact that host when the preview opens.
:Measure: ``default-src 'self'`` in the header. Measured in Chromium: no request
   left for the other host; without the header one did.
:Test: The same browser test, with an image on a second host.

Hooks that act before a person has read anything
------------------------------------------------

:Today: Hooks run after the approval.
:Change: Storing runs every DataHandler hook (measured). One extension for
   automatic translation sends a changed text to its provider at once and does
   not ask for the workspace (read). Core's webhook for page changes sent
   nothing for a version (measured, with the process in live).
:Measure: None in code. The manual names the risk. Our own listeners get no
   event from storing.
:Test: Storing dispatches no provenance event.

Reading a proposal before the approval
--------------------------------------

:Today: The run's user and whoever may read the card.
:Change: Members of the workspace and administrators. A member with the
   Workspaces module can create a core preview link that needs no login and
   shows all waiting proposals. A frontend query with core's default
   restrictions shows the version to visitors (measured). On 13.4.42 a preview
   fills ``stdWrap.cache``, and the next visitor gets the proposed text
   (measured).
:Measure: Core's membership decides. We create no core preview link. A listener
   adds the workspace to the key of ``stdWrap.cache`` (measured, closes that
   way).
:Test: With the caches ``rootline``, ``pages`` and ``hash`` on a real backend,
   empty and filled: after a preview no entry a visitor reads holds the proposed
   text, and the visitor's page is unchanged. Again after a refusal. The test
   first proves that it finds a text a visitor's page did store.

Blocking the version of a record
--------------------------------

:Today: No proposal occupies anything.
:Change: A waiting proposal occupies its record and page in the proposal
   workspace. Editing live and in other workspaces goes on. The assistant's
   ``delete_record`` refuses a record that has a draft anywhere (read).
:Measure: Today's path as fallback.
:Test: With a proposal waiting, another user's run for the same record gets a
   card without a preview, and its approval writes live.

Many proposals from one run
---------------------------

:Today: Many calls in one turn make one long card.
:Change: Each call would be one write with its hooks and history entries.
:Measure: Only a turn with one call is stored, and a run waits at its first
   card. So a run holds at most one version.
:Test: A turn with two writes stores nothing. The test counts attempts to write.

Publishing something else than was shown
----------------------------------------

:Today: The tool runs again. A value a hook changes is reported after it is
   live.
:Change: A member can change the version, an editor the live row, a hook the
   published row, and another proposal the rest of the page.
:Measure: One proposal per page; both digests, compared inside the transaction;
   the whole row read back; rollback on a difference. Measured on SQLite: a hook
   that changed a column nobody proposed was rolled back, and the version was
   still there.
:Test: One test per cause. Each asserts that the live row is unchanged and that
   the answer names the cause.

Publication by somebody else than the approval
----------------------------------------------

:Today: Not possible. Nothing is stored.
:Change: The Workspaces module, a publishing date and any code with a command
   map could publish it, past the approver gate and the second approver.
:Measure: The publish stage of core, required before anything is stored.
:Test: The module's command map and ``workspace:autopublish`` leave the version
   alone. Without the workspace option nothing is stored.

What stays after a refusal, a cancelled run or a crash
------------------------------------------------------

:Today: The settled run. Its suspended state is cleared.
:Change: The version until it is discarded, and for good the entries in
   ``sys_history`` and ``sys_log``.
:Measure: Discarding in the one place that settles runs, the reaper, and the
   privacy purge.
:Test: Refusal, cancellation, a failed run and the purge, each reading the
   version table back. A crash between storing and suspending, then the reaper.

.. _adr-327-not-stopped:

What is not stopped
-------------------

- An approver who reads harmful text and approves it. A script the site prints
  raw runs once it is live.
- What a hook of the installation does with unread text.
- A member of the workspace who passes on a core preview link, or who moves a
  version to the publish stage and publishes it. That member may edit live.
- A frontend query without a workspace restriction, which shows the version to
  visitors, and a cache of an extension that leaves the workspace out of its
  key.
- A published value that a hook changed, on MySQL and MariaDB, when a hook also
  flushes a database cache. That ends the transaction, and the rollback fails.
  The answer then says that the change is live and differs.
- A live edit in the moment between the comparison and the write.
- Changes outside the row: file references, child records, categories, the
  visibility of the page. They do not ask again.
- Fields with no visible effect on the page, such as the description for search
  engines. The card's text shows them.
- The history and log entries of a refused proposal.
- ``delete_record`` while a proposal waits: it refuses.

.. _adr-327-plan:

Build plan
==========

Each step is one pull request with its tests. Lines are estimated, tests
included, and not measured. "Touches" names the sensitive areas. Step 1 also
brings the specification under ``specs/`` that names the suite for each
requirement.

The switch is ``tools.proposalWorkspace``, the uid of the workspace, 0 by
default. The code reads it from step 2 on; the settings form offers it with step
5, so no release offers half of the path.

.. list-table::
   :header-rows: 1
   :widths: 6 56 12 26

   * - Step
     - Content and proof
     - Lines
     - Touches
   * - 1
     - Store and discard one proposal: the column, the service with its
       conditions, the cache flush, reaper and privacy purge. No caller. Tests
       as a member who is no administrator, one per condition.
     - 700
     - access, database
   * - 2
     - Store when the run suspends, publish on approval, discard on refusal and
       settlement. Digests, transaction, read-back. One test per exit and per
       cause of a difference.
     - 750
     - access, approval flow, database
   * - 3
     - Preview address with the member check, the header for the whole
       workspace, the key of ``stdWrap.cache``. Test of the three caches on both
       core versions; browser test for script and foreign host.
     - 400
     - access
   * - 4
     - Link on the card, and the reason where there is no preview
       (nr_mcp_agent).
     - 200
     - approval flow (display)
   * - 5
     - Setting offered, manual, acceptance test over all four criteria in a
       browser. This record accepted, ADR-133, ADR-134, ADR-136, ADR-172 and
       ADR-198 amended.
     - 350
     - approval flow

**Smallest usable set: steps 1 to 4.** After them a person sees the proposal in
the preview and publishes exactly that version, and a refusal leaves no version.
None of the four can be left out. Step 5 lets an administrator switch it on.

Cards that wait when the update is installed have an empty column and take
today's path. Installations that name no workspace change nothing.

Later stages, each with its own measurement: the other field writers, new
elements, then relations, moves, deletions and translations. Tables without
versions, such as ``sys_redirect``, files and remote tools never take part.

.. _adr-327-unmeasured:

Not measured
============

- MySQL, MariaDB and PostgreSQL. The prototype ran on SQLite. The failing
  rollback is described by :php:`AssignmentScopeTransaction` and was not tried.
- A real site package, and how its pages look with this header.
- Records with translations, and whether storing makes further versions of them.
- The extension for automatic translation while storing. Its code was read.
- Two runs that store on one page at the same moment.

.. _adr-327-consequences:

Consequences
============

● An approver sees the proposal on the page before deciding.

● The approval is bound to the whole record and to the stored value.

● Later stages can show new elements, which core previews from a workspace.

◐ Core decides who sees and who publishes. We add no rights of our own.

✕ Two paths exist side by side for good, because not every write is stored.

✕ An editor without the right to publish keeps today's path.

✕✕ A write happens before a person has seen it. Live content does not change,
but rows, hooks and history do. This changes what :ref:`ADR-134 <adr-134>` and
:ref:`ADR-136 <adr-136>` promise, and step 5 amends them.

.. _adr-327-alternatives:

Alternatives considered
=======================

**Show the proposal without storing it.** One request lays the proposed values
over the live rows; the approval runs the tool as today. Rejected.

- *It reached visitors.* Measured on both versions with a full page request: the
  root line cache took the proposed page title under the key visitors use, and
  the next visitor saw it in the breadcrumb. The entry lives 30 days by default.
  A guard for this cache could be built, but core does not know that such a
  request is a preview, so every cache of core and of extensions needs one.
- *It runs the tool on the approval*, which the decision of 2026-11-24 excludes.
- *It ends at field changes.* It cannot show new elements.

In its favour: it writes nothing before the approval, so no hook acts early,
nothing has to be discarded, and an editor without the right to publish gets a
preview. Twelve tested values looked the same in the preview and live. Its
additions for comparing and reading back are the same as for storing.

**A chat that requires a draft workspace.** The configuration of
:ref:`ADR-293 <adr-293>` and core's workspace preview exist today and cover new
elements. The card comes before the version, so the approver of a live chat
still sees no preview before deciding.

**Links only.** The card links to the page as it is. That exists and does not
show the proposal.

**Write inside a transaction, render, roll back.** Rejected: hooks run before
the approval, and on MySQL and MariaDB a cache flush can commit the write.

**Let the approver publish in the Workspaces module.** It gives up the binding
between the card and what becomes live, and the second approver.
