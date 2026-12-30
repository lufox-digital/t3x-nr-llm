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

An approver is to see the page with the proposed change before the change goes
live. Two ways do that:

- **Store first.** The proposal becomes a workspace version, and the approval
  publishes that version. The product owner chose this on 2026-11-24.
- **Render only.** The proposal stays where it is today, in the sealed state of
  the waiting run. One frontend request shows the page with the proposed values
  laid over the stored row. The approval writes as it does today.

For the first stage, field changes by ``update_content_element`` and
``update_page_metadata`` in live chats, rendering can meet the same four
acceptance criteria, two of them with a small addition, and it gives an attacker
less (:ref:`comparison <adr-327-comparison>`). **This record therefore
recommends rendering for the first stage and asks the product owner to decide
again before anything is built.** The design and the build plan for storing are
complete below, so either answer can be built.

Nothing of either way is built. What this record says about TYPO3 and this
extension has its file, line and tag or commit in
``specs/evidence/adr-327-proposal-preview.md``, marked *read* or *measured*.
TYPO3 was read at 13.4.42 and 14.3.12 and measured at 13.4.42, 14.3.12 and
14.3.14 on 2026-12-31.

.. _adr-327-context:

Context
=======

**An approval runs the tool today.** :php:`ToolLoopService` suspends the run
before any call of the turn is executed (:ref:`ADR-134 <adr-134>`,
:ref:`ADR-141 <adr-141>`). On resume it makes the preview lines again, compares
them (:ref:`ADR-184 <adr-184>`) and executes the calls. A staged change cannot
take that path: the second preview would show the proposed value as the current
one. An approval of a staged change publishes recorded rows and does not run the
tool.

**A workspace holds one version per record.**
:php:`DataHandler::process_datamap()` changes an existing version in place.
Measured: two runs that change two fields of one element end in one version with
both changes.

**A workspace preview shows the whole workspace.** Measured: with two proposals
on one page, the preview shows both, and publishing one makes only that one
live. The approver then did not see what went live.

**Publishing writes the whole row.** :php:`DataHandlerHook::version_swap()`
writes the version over the live row, apart from a few kept fields. Measured: a
live edit of another field, made after staging, is overwritten.

**Publishing has its own rights.** :php:`WorkspacePublishGate::isGranted()` asks
for an administrator, an owner of the workspace, or a member with access to
live. Measured: a member without access to live can stage and cannot publish.

**The proposal workspace is not the approver's workspace.** A frontend link
shows the workspace the backend user works in, so in a live chat it shows live.
The chat's ``ChangePresenter::previewUrl()`` answers with an empty string when
the two differ. Core's preview link needs no login and opens the whole workspace
for 48 hours by default.

**A waiting run ends in more ways than a decision.** An ordinary chat leaves the
run waiting when its user writes on. ``nrllm:privacy:purge`` deletes waiting
runs after the retention window, 30 days by default, without an exit that could
discard a version.

**Five records state what storing contradicts.** :ref:`ADR-134 <adr-134>` and
:ref:`ADR-136 <adr-136>`: a declared write suspends before it runs.
:ref:`ADR-133 <adr-133>` and :ref:`ADR-172 <adr-172>`: the approver gate and
the second approver stand between a proposal and a write. :ref:`ADR-198
<adr-198>` keeps publishing out of its writers. Rendering contradicts none.

.. _adr-327-settled:

Settled by the product owner on 2026-11-24
==========================================

- In a chat inside a workspace, the approval keeps the version there.
  Publishing is a separate act.
- A live chat stores the proposal in a workspace of its own that an
  administrator names. The approval publishes exactly the stored version and
  does not run the tool again.
- New elements stay hidden until a later stage decides.
- The first stage covers ``update_content_element`` and
  ``update_page_metadata`` in live chats.

.. _adr-327-comparison:

Storing and rendering compared
==============================

A throw-away prototype of both ways ran as functional tests on the three core
versions, with EXT:fluid_styled_content and EXT:seo. The prototype is not part
of this repository.

.. list-table::
   :header-rows: 1
   :widths: 24 38 38

   * - Acceptance criterion
     - Store first
     - Render only
   * - The card leads to a preview with the new state; the live page keeps the
       old one
     - Can be met with an address of our own. Core's link shows live, or shows
       the whole workspace.
     - Can be met. Measured with the prototype for heading, text, page title,
       description and menu. A visitor's page stayed the same with real page and
       fragment caches.
   * - After the approval exactly the shown state is live
     - Can be met only while no other proposal is on the page.
     - Can be met with one addition: write, read back and compare in one
       transaction, and roll back on a difference. Measured: twelve values gave
       the same page in the preview and live; a value that a hook changed was
       rolled back.
   * - Nothing is left after a refusal or a cancelled run
     - Can be met for the version, if every exit discards. The text stays in
       ``sys_history`` (measured).
     - Met, because nothing is stored. No row of the six tables compared changes
       (measured).
   * - A record changed live in the meantime: nothing is published, and the
       reason is given
     - Can be met by a digest of the live row.
     - Can be met with one addition. The card binds the shown fields today; a
       digest of the whole record joins the stored preview
       (:php:`PreviewPlanInterface`), which the resume compares already.

Rendering has the lower risk because nothing happens before the approval: no
hook, no history entry, no occupied version, no row another person can publish,
nothing to clean up after a crash. It also works for an editor without the right
to publish and without EXT:workspaces.

What rendering costs:

- It shows what core's record functions deliver. An extension that reads
  ``tt_content`` with a query of its own shows the old text (measured). Storing
  has the same gap unless that code asks for the workspace version.
- It does not cover new elements, moves or relations. A later stage may still
  need storing.
- The preview is computed with :php:`DataHandler::checkValue()`, without the
  hooks of the installation. A hook that changes the value makes the approval
  fail with a reason instead of publishing something else. What such a hook did
  outside the database stays done.
- The write needs one transaction over all its tables. An installation that maps
  tables to another connection gets no preview and keeps today's path.

.. _adr-327-decisions:

Open points and recommendations
===============================

The first point decides which of the others apply.

Store or render
---------------

**Recommended: render only, for the first stage.** Cost: the decision of
2026-11-24 is asked again, and a later stage for new elements needs its own
answer. Alternative: store first, as designed in the rest of this record.

What the preview may do in the browser
--------------------------------------

**Recommended, for both ways: a page whose scripts do not run.** The response
carries ``Content-Security-Policy: sandbox`` and ``Cache-Control: no-store``.
Cost: sliders and other scripted parts stand still, and web fonts may be
missing. Alternative: ``sandbox allow-scripts``, which runs scripts without the
backend cookie (measured in Chromium 146). Never together with
``allow-same-origin``: that gives the script the backend session back.

Who opens the preview
---------------------

**Recommended, for both ways: an address of our own that needs a backend
session**, names the run, the call and the digest of the turn, and asks the same
question as the card (:php:`ToolPreviewInterface::mayViewerReadPreview()`).
Cost: no preview where the site has another host than the backend and no cookie
domain covers both, because the session cookie is not sent there. Alternative: a
signed address valid for a few minutes, which anybody who gets the link can
open.

A preview that shows only this proposal
---------------------------------------

**Recommended when storing: one waiting proposal per page**, enforced by a
unique key in the ledger. Another call for that page takes today's path, card
first and write after. Cost: an ignored card blocks previews for its page until
it ends. Alternative: lay only the ledger's rows over the page, which is the
mechanism of rendering. One workspace per run was rejected: the administrator
names one.

Hooks that act before the approval
----------------------------------

**Recommended when storing: a readiness check that lists every registered
DataHandler hook, and stages nothing until an administrator has confirmed that
list.** A changed list switches staging off. Cost: every extension update can
switch it off. Alternative: name the hooks in the manual only. Core has no
switch that keeps foreign hooks out of one write.

Which runs are staged
---------------------

**Recommended when storing: only runs whose caller asks for it**, which is the
chat, only in live, and only when the turn holds exactly one call that needs
approval. Cost: A2A tasks, background runs and turns with several writes keep
today's path. A chat inside a workspace writes its version after the approval,
as today. Alternative: every live run, which also stages where no card with a
preview exists.

How long a stored proposal waits
--------------------------------

**Recommended when storing: seven days, adjustable, then the run is cancelled
and the version discarded.** The privacy purge does the same before it deletes a
waiting run. Cost: a card older than that is gone. Alternative: no limit, which
leaves unread model text in the database until somebody looks.

What counts as a live change
----------------------------

**Recommended, for both ways: every column of the live row**, without the time
of the last change, the sort order and the version columns, as a keyed digest
(:ref:`ADR-298 <adr-298>`). On a difference nothing is written, the card comes
back with the current values and names the reason (:ref:`ADR-184 <adr-184>`).
Cost: an unrelated edit of the record also asks again. Alternative: only the
fields of the call, which lets storing overwrite the unrelated edit.

Traces after a refusal
----------------------

**Recommended when storing: leave the history and the log as core wrote them**,
and say so in the manual. Cost: refused text stays readable for people with
access to the history. Alternative: delete the rows of the version, which
removes the record of what the model wrote.

Core versions
-------------

**Recommended when storing: stage only on TYPO3 13.4.42, 14.3.14 or newer.**
Older releases let a workspace member skip review stages
(TYPO3-CORE-SA-2026-038). Cost: older installations keep today's path.
Alternative: raise the requirement of the whole extension.

New elements
------------

Settled: they stay hidden, and the first stage does not touch them.

.. _adr-327-design:

Design for storing
==================

**Ledger.** A table records per staged row the run, the call, the workspace, the
table, the live uid, the version's uid, a keyed digest of the version and of the
live row, the page, a state and the time. It holds no text. The entry is written
before the staged write and completed after it. It outlives the run, because
settling clears ``suspended_state`` and the purge deletes the run.

**Staging.** The loop stages in :php:`ToolLoopService::approvalSuspension()`,
after the preview lines were made in live. The acting user must be a member of
the named workspace and allowed to publish from it, and the workspace must hold
no version of the row. The workspace must exist, have no publishing date and not
be limited to the publish stage. Otherwise the call takes today's path, and the
card says so.

**Approval.** The run is claimed and gated as today. For the whole turn, before
anything is written, both digests are compared. One command map publishes the
ledger's rows as the run's owner, inside a transaction that is rolled back
unless the live row reads back as the staged version. The write fence, the audit
step and the provenance event of :ref:`ADR-187 <adr-187>` apply to the
publication.

**Nobody else publishes.** A ``processCmdmap_beforeStart`` hook takes the
publication of a ledger row out of every command map except the approval's own.
Measured with the command map that the Workspaces module and
``workspace:autopublish`` use. The hook must run after core's own, so this
extension has to load after EXT:workspaces. The approval is recognised by an
object the runtime holds, never by a value of a request.

**Every exit discards.**

.. list-table::
   :header-rows: 1
   :widths: 40 60

   * - Exit from the wait
     - What happens to the version
   * - Approved, and a digest differs
     - Live row changed: discarded, staged anew, asked again. Version changed by
       a person: kept and reported, and the call takes today's path.
   * - Denied, in the request or by the worker
     - Discarded in that segment. The denial stands even when that fails.
   * - Cancelled: chat, inbox, command, ended process
     - Discarded by the cancelling request, else by the reaper.
   * - Stopped by the four-eyes rule of a process
     - As cancelled.
   * - Suspension could not be stored
     - Discarded at once, else by the reaper.
   * - State unreadable, resume guard refuses, user or configuration gone
     - Run failed: by the reaper. Run still waits: by the age limit.
   * - Crash between ledger entry, version and suspension
     - By the reaper: no waiting run, no version.
   * - Crash between publication and settlement
     - By the reaper: a row whose live digest is the staged one is closed, never
       published again.
   * - Privacy purge of a waiting run
     - Cancelled and discarded before the run is deleted.
   * - Live record deleted by a person
     - Core discards the version. The reaper closes the entry.

Discarding removes only a version whose digest is the staged one.

.. _adr-327-render-design:

Design for rendering
====================

**Address.** A frontend middleware after the backend user's authentication reads
the run, the call and the digest of the turn from the address. The run must
still wait for this turn, and the backend user must be allowed to read the card.

**Values.** They come from :php:`StructuredPreviewInterface`, which authorises
against the reader, and pass through :php:`DataHandler::checkValue()`.

**Overlay.** Listeners on core's events put the values onto the one record:
before and after the language overlay, when a content object starts, when the
page is resolved, and when a menu is built. They act only while the middleware
has set the overlay for the request.

**Caches.** The middleware switches the frontend cache off for the request. On
TYPO3 13.4.42 that is not enough: ``stdWrap.cache`` stores the fragment all the
same, so a listener gives such an entry a key nobody reads.

**Approval.** Both tools implement :php:`PreviewPlanInterface` with a digest of
the whole record and of the computed values. The resume compares them already.
The write runs in :php:`AssignmentScopeTransaction`, is read back and compared
with the approved values, and is rolled back on a difference.

.. _adr-327-attacker:

What an attacker gains, and what stops it
=========================================

The attacker controls text the model reads, a page, a file or an external
address, and has no login. Or the attacker is an editor of another part of the
site. The attacker wants the model to propose something. Each entry names the
state today, what storing changes, the measure and the test that proves it, and
what rendering changes instead.

Script in the preview
---------------------

:Today: Nothing unapproved is rendered. The card shows text.
:Storing: The approver opens the proposal as a page, in the browser that holds
   the backend session. The rich text editor's rules and core's templates remove
   or escape script; a template of the site that prints a field raw does not
   (measured). A script on the same host can act as the approver, the approval
   included.
:Measure: ``Content-Security-Policy: sandbox`` on every frontend response that
   shows the proposal workspace, core's preview links included.
:Test: A functional test asserts the header for the preview, for a member who
   works in that workspace and for a core preview link. A browser test with a
   heading that holds a script, printed raw, asserts that no request reaches the
   backend; without the header the same test must fail.
:Rendering: The same gain and the same measure, on one address.

Hooks that act before a person has read anything
------------------------------------------------

:Today: Hooks run after the approval.
:Storing: Staging runs every DataHandler hook (measured). The hook of
   thieleundklose/autotranslate 3.8.0 translates a changed record at once and
   does not ask for the workspace (read), which costs money and hands the text
   to a provider. Core's own webhook for page changes sent nothing for a
   version, because the version's uid leads to no site (measured, with the
   process's workspace aspect at live). Mail goes out when a workspace stage
   changes, and staging changes none (read). Indexing extensions were not
   examined.
:Measure: The confirmed list of hooks. Our own listeners do nothing for a staged
   row.
:Test: A hook that is not on the confirmed list keeps the loop from staging; the
   test counts attempts to write, not versions. A second test asserts that the
   provenance event is not dispatched by staging.
:Rendering: The gain does not exist. No write happens.

Reading a proposal before the approval
--------------------------------------

:Today: The run's user and whoever may read the card.
:Storing: Every member of the workspace and every administrator, in the module,
   the page module and the history. The module leaves out pages the member may
   not see. A core preview link does not: any member with access to the
   Workspaces module can create one (read), it needs no login and shows all
   waiting proposals (measured), so an editor of another part of the site who is
   a member reads them all. A frontend query with core's default restrictions
   shows the stored version to visitors (measured). On TYPO3 13.4.42 a workspace
   preview fills ``stdWrap.cache``, and the next visitor gets the proposed text
   (measured).
:Measure: Our card links to our own address and creates no core preview link.
   The manual tells the administrator to add only approvers as members. A
   listener keeps fragments of the proposal workspace out of ``stdWrap.cache``.
:Test: With the page and fragment caches on a real backend, a visitor's page is
   the same before and after a preview, on both core versions. A user who may
   not read the card gets the live page.
:Rendering: Only who may read the card. No row exists that a query could show.
   The cache test is the same.

Blocking the version of a record
--------------------------------

:Today: No proposal occupies anything.
:Storing: A waiting proposal occupies the one version of its record in the
   proposal workspace, and its page. People who edit live or in other workspaces
   are not blocked. The assistant's ``delete_record`` refuses a record that has
   a draft anywhere, so a waiting proposal blocks it for everybody (read).
:Measure: The fallback to today's path, the age limit, and a count in
   ``delete_record`` that leaves out rows of the ledger, whose versions are
   discarded first.
:Test: With a proposal waiting, a second run for the same record gets a card
   without a preview and its approval writes live; ``delete_record`` succeeds
   and leaves no version.
:Rendering: The gain does not exist.

Many proposals from one run
---------------------------

:Today: Many calls in one turn make one long card.
:Storing: Each call would be one write, with its hooks and history entries. An
   injected text could fill the workspace.
:Measure: One staged call per turn. A run waits at its first card, so a run
   holds at most one staged row. Ten open entries per user, then today's path.
:Test: A turn with two writes stages nothing. The eleventh run of a user stages
   nothing. Both count attempts to write.
:Rendering: Nothing is written. The existing limit of the card applies.

Publishing something else than was shown
----------------------------------------

:Today: The tool runs again. The card binds the whole value of the fields it
   shows, for these two tools. A value a hook changes is reported after it is
   live.
:Storing: The version can be changed by a member, the live row by an editor, the
   command map by core, which adds dependent records, and the page shows other
   proposals.
:Measure: Both digests, a command map that must equal the ledger's rows after
   all hooks ran, read-back inside the transaction, and one proposal per page.
:Test: One test per cause: a member edits the version, an editor edits another
   field live, a hook adds a row, a hook changes the published value. Each
   asserts that the live row is unchanged and that the answer names the cause.
:Rendering: The record digest, and the read-back inside the transaction.

Publication by somebody else than the approval
----------------------------------------------

:Today: Not possible. Nothing is stored.
:Storing: The Workspaces module, a publishing date and any code with a command
   map can publish it, past the approver gate and the second approver.
:Measure: The hook that takes ledger rows out of foreign command maps, and no
   publishing date on the workspace.
:Test: The module's command map, ``workspace:autopublish`` and an administrator
   publish another row and not the ledger's row. With the hook removed, the test
   must fail.
:Rendering: The gain does not exist.

What stays after a refusal, a cancelled run or a crash
------------------------------------------------------

:Today: The settled run. Its suspended state is cleared.
:Storing: The version until it is discarded, and for good the entries in
   ``sys_history`` and ``sys_log`` (measured: three history rows, one with the
   text). A crash leaves the version until the reaper runs.
:Measure: The table of exits, the reaper as a scheduled command, and a status
   report that warns when it has not run for a day while entries are open.
:Test: One test per row of the table of exits, each reading the version table
   back. The crash cases stop the process between two steps by a throwing double
   and then run the reaper.
:Rendering: Nothing but the settled run.

.. _adr-327-not-stopped:

What is not stopped
-------------------

In both ways:

- An approver who reads harmful text and approves it.
- A script the site prints raw, once it is live. The sandbox covers the preview.
- A live edit in the moment between the comparison and the write, as in
  :ref:`ADR-184 <adr-184>`.
- A cache of an extension that ignores core's instruction not to cache.

Only when storing:

- What a confirmed hook does with unread text.
- Members of the proposal workspace who read proposals, or pass on a core
  preview link that shows them all.
- A frontend query without a workspace restriction that shows the version to
  visitors.
- The history and log entries of a refused proposal.
- Code that writes the tables without the DataHandler.

.. _adr-327-plan:

Build plan
==========

Each step is one pull request with its tests. Sizes are estimated changed lines,
tests included, and not measured. "Touches" names the sensitive areas: access,
approval flow, database. No step starts before the product owner has decided,
and before a specification under ``specs/`` names the suite for each
requirement.

.. _adr-327-plan-render:

Plan for rendering
------------------

The switch ``tools.proposalPreview`` is off by default. Step 1 works without it.

.. list-table::
   :header-rows: 1
   :widths: 6 54 14 26

   * - Step
     - Content and proof
     - Lines
     - Touches
   * - 1
     - Digest of record and values in the preview plan of both tools; write,
       read back, compare, roll back. Functional tests: another field edited
       live, a hook that changes the value.
     - 500
     - approval flow, database
   * - 2
     - Overlay for one request with its listeners and the guard for
       ``stdWrap.cache``. No address yet. Functional tests on both core versions
       with real cache backends.
     - 700
     - none
   * - 3
     - Address, session and read check, digest of the turn, sandbox header.
       Functional tests for each refusal; browser test for the script.
     - 500
     - access
   * - 4
     - Link on the card in nr_mcp_agent, only where the address answers.
     - 250
     - approval flow (display)
   * - 5
     - Acceptance test over all four criteria in a browser, manual, and this
       record rewritten and accepted.
     - 350
     - none

.. _adr-327-plan-store:

Plan for storing
----------------

The switch is ``tools.proposalWorkspace``, the uid of the workspace. It is 0,
which means off, until an administrator names one. Steps 1 to 8 read it; it
appears in the settings with step 9, so no release offers half of the path.

.. list-table::
   :header-rows: 1
   :widths: 6 54 14 26

   * - Step
     - Content and proof
     - Lines
     - Touches
   * - 1
     - Setting and readiness check: workspace, core version, publishing date,
       stage limit, confirmed hooks. Functional test per reason to refuse.
     - 450
     - access
   * - 2
     - Ledger table and repository with its unique keys. Functional tests for
       two writers that compete for one page.
     - 500
     - database
   * - 3
     - Service that stages and discards one row. No caller. Functional tests as
       a non-administrator on both core versions, discard failing halfway
       included.
     - 700
     - access, database
   * - 4
     - Hook that keeps ledger rows out of foreign command maps; count in
       ``delete_record``. Tests: module, autopublish, administrator.
     - 400
     - access, database
   * - 5
     - Reaper command, age limit, privacy purge, status report. One test per
       exit without a request.
     - 550
     - approval flow, database
   * - 6
     - Staging in the approval scan, asked for by the caller; every exit with a
       request discards. One test per exit.
     - 800
     - approval flow, database
   * - 7
     - Approval publishes the ledger's rows: digests, transaction, fence, audit
       step, provenance. One test per cause of a difference.
     - 900
     - access, approval flow, database
   * - 8
     - Address for the preview, sandbox header for the whole workspace, guard
       for ``stdWrap.cache``. Functional and browser tests.
     - 600
     - access
   * - 9
     - Setting offered; the chat asks for staging and links to the preview
       (nr_mcp_agent).
     - 350
     - approval flow
   * - 10
     - Acceptance test over all four criteria in a browser, manual, this record
       accepted, and the amendments of ADR-133, ADR-134, ADR-136, ADR-172 and
       ADR-198 written.
     - 450
     - none

Later stages, each with its own measurement: the other field writers, new
elements, then relations, moves, deletions and translations. Tables without
versions, such as ``sys_redirect``, files and remote tools never take part in
storing.

.. _adr-327-unmeasured:

Not measured
============

- A real site package. The prototype used core's own content rendering.
- Translations in the overlay, and a run started in a draft workspace.
- MySQL, MariaDB and PostgreSQL. The prototype ran on SQLite; the rollback on
  MySQL and MariaDB has the limits :php:`AssignmentScopeTransaction` describes.
- autotranslate while staging. Its code was read. Core's page webhook with the
  workspace aspect set to the proposal workspace.
- How a page looks inside the sandbox.

.. _adr-327-consequences:

Consequences
============

With either way:

● An approver sees the proposal on the page before deciding.

● The approval is bound to the whole record and to the value that is stored.

✕ Two paths exist side by side for good, because not every write can be
previewed.

When storing:

✕✕ A write happens before a person has seen it. Live content does not change,
but rows, hooks and history do.

✕✕ Every way a run can end has to discard, and a missed one leaves unread text
in the database.

✕ An editor without the right to publish keeps today's path.

When rendering:

◐ The records on approval stay as they are. Nothing is written before a
decision.

✕ The preview follows core's rendering events. A core release that changes them
breaks the preview, not the write.

.. _adr-327-alternatives:

Alternatives considered
=======================

**Links only.** The card links to the page as it is. That exists and does not
show the proposal.

**Write inside a transaction, render, roll back.** Every query would see the
proposal. Rejected: hooks run before the approval, and on MySQL and MariaDB a
cache flush through ``TRUNCATE`` commits the write.

**Let the approver publish in the Workspaces module.** It gives up the binding
between the card and what becomes live, and the second approver.
