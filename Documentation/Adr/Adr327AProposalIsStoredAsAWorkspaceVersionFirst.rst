.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-327:

=====================================================================
ADR-327: A proposal is stored as a workspace version before approval
=====================================================================

:Status: Accepted
:Date: 2026-11-24
:Amends: :ref:`ADR-133 <adr-133>` (what the approver releases),
         :ref:`ADR-134 <adr-134>` (a write before the approval),
         :ref:`ADR-136 <adr-136>` (what the card shows),
         :ref:`ADR-172 <adr-172>` (what the second approver sees),
         :ref:`ADR-198 <adr-198>` (two writers can write a version first)
:Authors: Lufox Digital GmbH

.. _adr-327-summary:

Short version
=============

An approver sees the page with the proposed change before the change goes live.
The proposal is stored as a workspace version first, the card links to a preview
of that version, and the approval publishes exactly that version without running
the tool again. The product owner chose this on 2026-11-24.

The first stage covers field changes by ``update_content_element`` and
``update_page_metadata`` in live chats, for records with images and with
translations too. It is off until an administrator names a workspace for
proposals. Five steps make it work from the card to the published page, a sixth
offers the setting (:ref:`build plan <adr-327-plan>`).

Showing the proposal without storing it was examined and is rejected: it wrote
the proposed page title into a cache that visitors read
(:ref:`alternatives <adr-327-alternatives>`).

All six steps of the build plan are built. The live chat of nr_mcp_agent asks
for storing. :ref:`What remains <adr-327-remains>` is listed below the plan.

What this record says about TYPO3 and this extension has its file, line and
version in ``specs/evidence/adr-327-proposal-preview.md``, marked *read* or
*measured*. The measurements ran on TYPO3 13.4.42 and 14.3.14 with a throw-away
prototype.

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

**One call makes several versions.** Measured for a changed heading or page
title: core also makes a version of every file reference of the record, and of
every translation with the file references of that translation. Publishing or
discarding the record's version takes its file references along and leaves the
versions of the translations behind.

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

**When a proposal is stored.** All of this holds; in every other case the call
takes today's path, and the card says why it has no preview.

- The caller asks for it. Only the live chat does, not the tool playground, an
  editor action or background work. A run that waited for a remote agent goes on
  in the background and stores nothing after that.
- The run works in live and is not bound to an assignment scope
  (:ref:`ADR-295 <adr-295>`).
- The turn holds exactly one call that needs approval, and that call is one of
  the two tools.
- The call would run if it was approved now. Storing runs the tool before a
  person decided, so the gates between an approval and the execution are asked
  first, through the same methods: the offered tools, the tool policy, the
  invocation rules with a complete history, the pinned instructions, a process
  that was ended, and the claim and the fence of the segment. A refusal, a gate
  that throws and a card without a preview of the call store nothing.
- The named workspace exists and publishes only from its publish stage.
- The run's user is a member and may publish from it. In a workspace with stages
  of its own, only an owner or an administrator can move a version to the
  publish stage, so the user must be one (measured).
- The workspace holds nothing on that page.
- All tables lie on one database connection, and the new column exists.

**What belongs to a proposal.** The version of the record and the versions of
its file references. The versions of the translations are copies without a
change; they are discarded at once. A user who may not change file references
gets no preview for a record that has some, because the publication would leave
their versions behind. Everything else is unexpected: a new row, a version of
another table, or a translation that takes over a changed value. Then nothing is
stored. Measured on both core versions: after publishing and after discarding
such a proposal no version was left in any versioned table.

**Storing.** The same tool runs once in the proposal workspace, inside one
transaction. One new column of the run names the workspace and the record first,
and then every version of the proposal, each with a keyed digest, and one digest
of the live rows under them. With them it notes the names of the columns that
the digests cover, and one digest that depends on the encryption key alone.
Nothing is stored either when another proposal appeared on the page at the same
moment. A value that did not take or an unexpected version rolls everything
back. The column holds no text. On MySQL and MariaDB a hook can commit in the
middle, and the process can die then. The column names the record in that case,
but no digest.

**Preview.** An address of our own shows the page in the proposal workspace, for
one request. :php:`BackendUserAuthentication::setTemporaryWorkspace()` lets only
members in. It does not ask whether the member may see the page (measured), so
the address also asks the card's question,
:php:`ToolPreviewInterface::mayViewerReadPreview()`. Both are asked on every
request. The address names the run, and it is no key: it shows the workspace
only to a person who may decide, and only while that run waits with the proposal
the card is about.

**Everybody else gets a refusal**, with status 403, ``Cache-Control: no-store``
and the same page for every reason. It says what to do and gives no reason, so
it tells nobody whether a run exists. The live page would be the wrong answer:
it would look like a preview without a change, and a person could then approve
something they did not see. An error page of the site does not replace it.

**The caches of the preview.** TYPO3 uses no page cache for a workspace. Yet
TYPO3 13.4 writes ``stdWrap.cache`` all the same, so a listener gives the entry
a key of its own there. A middleware adds ``no-store`` to every response that
shows the proposal workspace, also to a member who works in it and to a core
preview link.

**Approval.** The run is claimed, gated and audited as today. Where today's code
calls the tool, it publishes instead: inside one transaction it reads the run,
the versions and the live rows once and locks them, compares both digests, moves
the record's version to the publish stage, publishes it as the run's user, reads
every live row of the proposal back whole and compares it with the version that
was read. A difference, or a version that stays behind, rolls everything back.
The write fence, the audit step and the provenance event of
:ref:`ADR-187 <adr-187>` stay where they are.

**Nobody else writes in between.** MySQL, MariaDB and PostgreSQL lock the rows
until the transaction ends, and SQLite lets only one connection write at a time.
An editor who saves at that moment waits, and the edit is written after the
publication. An extension can still edit a row in the same request. The rows are
therefore compared once more right before core publishes.

**When the transaction ended early.** An extension can commit in the middle, and
a commit can fail with the outcome unknown. Then the rows decide the answer: all
versions waiting and all live rows as compared means that nothing was published.
Anything else is reported as live, at least in part. Rows that cannot be read
are reported as unknown, with the request to check the record.

**When a digest differs.** Both are compared before anything of the turn runs,
and again inside the transaction. Nothing is published, and the card comes back
with the reason, unless the gates refuse the call by now. A difference that only
the second comparison finds is the answer of the call. If a live row changed,
the versions are discarded and the proposal is stored anew. If a person changed
a version, all of them stay, and the call takes today's path.

**An update between storing and approval.** A new column is a normal case. The
note names the columns that existed when the proposal was stored, and only those
are compared, so the proposal is still published or discarded. Publishing writes
the whole version, so a new column has to hold the same in the version and in
the live row. If an editor used it in the live record since, the card is shown
again; if a member used it in the version, the version is theirs. What goes live
is therefore exactly what was shown, or the card is shown again. If a noted
column is gone or the encryption key is another one, nothing can be compared.
Then nothing is published, the versions stay, and the card comes back without a
preview.

**Discarding.** The filled column decides, never the setting, so switching the
setting off leaves nothing behind.

- A refusal and the end of a run discard at once, as the run's user. The four
  methods that end a run call one new method for it.
- ``nrllm:agent:reap`` discards for ended runs what was left. If the run's user
  is gone or no longer a member, it does so as core's command line
  administrator, as core's own publishing command does. It never touches a run
  that waits, is queued or is running.
- One transaction locks the run and the versions, compares them and removes
  them. What stops halfway is taken back.
- ``nrllm:privacy:purge`` discards before it deletes a run, finished or not. If
  that fails, the run is deleted all the same: the texts of a run are gone at
  the deadline in every case. Only the note stays, with the workspace, the
  record, the versions and their keyed digests, and the command names it until
  a later run can discard the versions. A note that cannot be read goes with
  the run, because nobody can say that it holds no text.
- Both commands work before the database update has added the column.
- Versions that a person changed since are kept, and the column is cleared.
- Versions that cannot be compared are kept, and so is the column. The same
  holds for what a store left that broke off before it noted its versions:
  no evidence says for certain whether a person edited them, because the history
  has no entry for a change past the DataHandler. The log and both commands name
  the run. When a person has removed the versions, the column is cleared.
- The purge locks the runs before it reads their columns and deletes them in the
  same transaction. A proposal stored at that moment is seen, or its store finds
  no run and leaves nothing.

A refusal stands even when discarding fails.

**Caches.** After storing and after discarding a page, the cache entries tagged
with that page are flushed. Core's own flush does not reach all of them.
Measured: without it the preview's breadcrumb kept the old title after storing
and could show a discarded title later. The live page is rendered again once.

**A wrong setting is told to the administrator.** The Tools module says whether
the named workspace works, and what to do when it does not: no number, no such
workspace, a missing extension, a missing database update, or a workspace that
publishes from every stage. It asks the method that storing asks first, so the
two cannot disagree. A wrong value stores nothing.

**Switching off lets waiting proposals finish.** Nothing new is stored. The link
of a waiting card, its approval and its refusal work as before. The workspace
counts as one for proposals as long as a run holds a proposal in it, so a member
at work there and core's preview link keep the headers and the separate cache
key. That costs one query, only for a request that shows a workspace.

.. _adr-327-decisions:

Open points and recommendations
===============================

A preview that shows only this proposal
---------------------------------------

**Recommended: one waiting proposal per page.** The check runs before storing
and once more after it; if two runs collide, both take today's path. If the
version on the page belongs to an older waiting run of the same user, that one
is discarded, because a person who writes on instead of deciding wants the new
proposal. Approving the older card then shows it again instead of writing, if
the call could still run; otherwise the run ends or refuses the call as without
a proposal. Cost: a colleague's waiting card blocks previews for that page.
Alternative: show one version only, which needs the overlay of the rejected way.

Hooks that act before the approval
----------------------------------

**Recommended: say it plainly, build nothing.** The manual, the text of the
setting and the release notes of the version that offers it say: other
extensions that react to a saved record, for example an automatic translation,
see the text already when it is stored, before the approval. Core has no switch
that keeps foreign hooks out of one write. The Configuration module of
EXT:lowlevel lists the registered hooks, and the manual says to read that list
before naming a workspace. Cost: the risk is the administrator's to judge.
Alternative: a list the administrator confirms, which every extension update
would switch off.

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
shows the proposal workspace. Cost: sliders stand still, files from other hosts
are missing, and so are web fonts, also those of the site itself (measured).
Alternative: a setting with further hosts, added when a site needs it.

Who opens the preview
---------------------

**Recommended: only a backend session of a member who may read the card.** Cost:
a second approver has to be a member too and gets no link otherwise. Where the
site has another host than the backend and no cookie domain covers both, the
person has to sign in to the backend on that host first; the card says so.
Alternative: core's preview link, which anybody who gets it can open and which
shows all waiting proposals.

What counts as a live change
----------------------------

**Recommended: every column of the live rows of the proposal**, the record and
its file references, except ``tstamp``, ``SYS_LASTCHANGED``, the sort order and
the version columns. Measured: a visitor changes ``SYS_LASTCHANGED`` by opening
the page. Cost: an unrelated edit of the record also asks again. Alternative:
only the fields of the call, which would overwrite the unrelated edit.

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

A card that can never have a preview
------------------------------------

**Open.** While a workspace is named, the card of a tool that this record does
not cover, such as a new page, says "There is no preview for this kind of change.
Decide with the text on this card." The product owner decides whether this
sentence stays there, after seeing the card.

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
:Measure: Core's membership and the card's question decide. We create no core
   preview link. A listener changes the key of ``stdWrap.cache`` (measured,
   closes that way).
:Test: With the caches ``rootline``, ``pages`` and ``hash`` on a real backend,
   empty and filled: after a preview no entry a visitor reads holds the proposed
   text, and the visitor's page is unchanged. Again after a refusal. The test
   first proves that it finds a text a visitor's page did store. Signed out, no
   right to the run, no right to the page, a run that ended and a proposal that
   was replaced: each gets the same refusal, compared as a whole answer.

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
:Measure: Only a turn with one call that needs approval is stored, and a run
   waits at its first card. So a run holds at most one proposal.
:Test: A turn with two writes stores nothing. The test counts attempts to write.

Publishing something else than was shown
----------------------------------------

:Today: The tool runs again. A value a hook changes is reported after it is
   live.
:Change: A member can change the version, an editor the live row, a hook the
   published row, and another proposal the rest of the page.
:Measure: One proposal per page; both digests, compared inside the transaction
   from locked rows; every row of the proposal read back whole; rollback on a
   difference. Measured
   on SQLite: a hook that changed a column nobody proposed was rolled back, and
   the version was still there.
:Test: One test per cause, each also for an element with an image and one with a
   translation. Each asserts that the live rows are unchanged and that the
   answer names the cause.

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
:Measure: Discarding on a refusal and whenever a run ends, the clean-up command,
   and the privacy purge.
:Test: Refusal, cancellation, a failed run and the purge, for a text element, an
   element with an image, one with a translation, one with both, and a page.
   Each reads every versioned table back. A crash at each point of storing and
   discarding, then the clean-up command.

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
  The answer then says that the change is live and may differ.
- An edit that an extension makes in the same request while core already carries
  out the publication. The approved row can go live over it.
- Live changes outside the record and its file references: categories, other
  elements, the visibility of the page. They do not ask again.
- Fields with no visible effect on the page, such as the description for search
  engines. The card's text shows them.
- The history and log entries of a refused proposal.
- ``delete_record`` while a proposal waits: it refuses.

.. _adr-327-plan:

Build plan
==========

Each step is one pull request with its tests. "Touches" names the sensitive
areas. Lines are estimated, tests included. The estimate rests on eight merged
pull requests of this kind in this repository: seven had more than 1,200 added
lines, the largest 2,495, and more than half of the lines were tests. Step 1
also brings the specification under ``specs/`` that names the suite for each
requirement.

The switch is ``tools.proposalWorkspace``, the uid of the workspace, 0 by
default. The settings form offers it only together with the whole path. With 0,
and no proposal that is still stored, no header and no cache key changes.

.. list-table::
   :header-rows: 1
   :widths: 6 56 12 26

   * - Step
     - Content and proof
     - Lines
     - Touches
   * - 1
     - Store and discard one proposal: the column, the service with its
       conditions, the cache flush, clean-up command and privacy purge. No
       caller. Tests as a member who is no administrator, one per condition, per
       kind of record and per crash point.
     - 1,500
     - access, database
   * - 2
     - Store when the run waits, for a caller that asks; discard on a refusal
       and at the end of a run. One test per exit.
     - 1,400
     - access, approval flow, database
   * - 3
     - Publish on approval: digests, transaction, read-back, the reason on the
       card. One test per cause of a difference.
     - 1,600
     - access, approval flow, database
   * - 3a
     - Six conditions for a caller (:ref:`built
       <adr-327-before-the-first-caller>`), before anybody asks for storing.
     - 1,500
     - access, database, data protection
   * - 4
     - Preview address with both access questions, the header, the key of
       ``stdWrap.cache``. Address and reason in :php:`PendingCallView`, and the
       link in the approvals inbox of this extension. Test of the three caches
       on both core versions; browser test for script and foreign host.
     - 1,300
     - access, approval flow (display)
   * - 5
     - Link on the card of the chat, and the reason where there is no preview
       (nr_mcp_agent).
     - 400
     - approval flow (display)
   * - 6
     - Setting offered, manual, release notes, acceptance test over all four
       criteria in a browser, for text, image and translation. This record
       accepted, ADR-133, ADR-134, ADR-136, ADR-172 and ADR-198 amended.
     - 700
     - approval flow

**Smallest usable set: steps 1 to 5.** After them a person sees the proposal in
the preview and publishes exactly that proposal, and a refusal leaves no
version. Steps 3 and 4 do not depend on each other. Step 6 lets an administrator
switch it on.

.. _adr-327-before-the-first-caller:

**Before the first caller (step 3a, built).** No code of this or another
extension asks for storing without these six conditions. Each has a test that
failed before its change; the mails needed no change, and their test fails when
a command names a recipient or core sends to default recipients.

- **Purge and store at the same moment.** The purge locks the runs and deletes
  them in one transaction. Tests:
  ``aStoreThatCommitsWhileThePurgeRunsKeepsItsNote``,
  ``nobodyElseStoresWhileThePurgeDeletes``,
  ``nothingIsStoredForARunThatIsGone``.
- **A store that broke off.** All it left stays, with the column. Test:
  ``theVersionsOfACutOffStoreStay``.
- **Not comparable is not changed.** The column is kept too. A new column of a
  table is no such case, because only the noted columns are compared. Tests:
  ``whatCannotBeComparedIsKeptWithItsNote``,
  ``aColumnThatAnUpdateAddedIsNoEdit``,
  ``aColumnThatAnUpdateAddedDoesNotGoLiveUnseen``,
  ``aProposalThatCannotBeComparedShowsTheCardAgain``.
- **Compare and remove as one.** Tests:
  ``anEditJustBeforeTheVersionsAreRemovedIsKept``,
  ``nobodyElseEditsWhatIsBeingRemoved``,
  ``aDiscardThatStopsHalfwayIsTakenBack``.
- **Mails.** Core mails only the recipients that a command names, and ours name
  none. Test: ``noStepOfAProposalSendsAMail``.
- **The deadline for data protection.** The texts of a run are gone when the
  retention ends, also when its versions cannot be discarded. Test:
  ``noTextOfARunOutlivesTheDeadline``.

Cards that wait when the update is installed have an empty column and take
today's path. Installations that name no workspace change nothing.

Later stages, each with its own measurement: the other field writers, new
elements, then relations, moves, deletions and translations. Tables without
versions, such as ``sys_redirect``, files and remote tools never take part.

.. _adr-327-remains:

**What remains.** The open sentence on the card
(:ref:`adr-327-decisions`), the later stages, and what the next section lists as
not measured. The acceptance test in a browser ran on TYPO3 14.3.14 for text,
image and translation: the approver sees the change, visitors do not, the
approval publishes it, and a refusal leaves no version.

.. _adr-327-unmeasured:

Not measured
============

- The whole path in a browser on TYPO3 13.4. The tests of each step ran there.
- MySQL, MariaDB and PostgreSQL beyond storing and publishing. A cache flush of
  an extension that ends the transaction was played with a ``COMMIT``.
- A real site package, and how its pages look with this header.
- Records with child records of other extensions, such as the items of an
  accordion. They count as unexpected, so such a record has no preview.
- How often a record has a translation that takes over a value, or no longer
  matches its original. Such a record has no preview.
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

✕✕ A write happens before a person has seen it. No text a visitor reads changes,
but core writes the time of change of the live file references, and on 13.4 also
the page of a reference that belongs to a translated page (measured). Hooks run,
and the history gets entries. This changes what :ref:`ADR-134 <adr-134>` and
:ref:`ADR-136 <adr-136>` promise.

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
