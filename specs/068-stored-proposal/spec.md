<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# A proposal is stored as workspace versions before its approval

Governing decision: ADR-327. An approver is to see the page with the proposed change
before it goes live. The proposal becomes a set of versions in a workspace an
administrator names; the approval publishes exactly that set. The first stage covers
field changes by `update_content_element` and `update_page_metadata` in live chats.

## Requirements of the first increment: store and discard

- **R1 The set.** A stored proposal is the version of the record and the versions of
  its file references. The unchanged versions of translations are discarded at once. A
  new row, a version of another record or a translation that takes a proposed value over
  means that nothing is stored.
- **R2 Conditions.** Nothing is stored, with a named reason, unless: the tool is one of
  the two; the database update ran; the workspace exists and publishes only from its
  publish stage; the user is a member, may publish from it, and owns it when it has
  stages of its own; the record is there; the workspace holds nothing on the page; one
  transaction covers the tables; every value took; and the user may change file
  references when the record has some.
- **R3 All or nothing.** Column and versions are written in one transaction. After a
  refusal or a failure neither a version nor a note is left, also when a hook committed
  in the middle.
- **R4 Discard.** The filled column decides, never a setting. The run's user discards. In
  the clean-up command and the purge, core's command line administrator does it when that
  user cannot. Versions a person changed are kept and the column is cleared. The run and
  the versions are locked, compared and removed in one transaction. What stops halfway is
  taken back.
- **R5 Clean-up.** `nrllm:agent:reap` discards for ended runs. It leaves runs alone that
  wait, are queued or are running.
- **R6 Purge.** `nrllm:privacy:purge` discards before it deletes a run, finished or not.
  The texts of the run are gone at the deadline in every case. Of a run whose proposal it
  could not discard only the readable note stays, and the command names it. A proposal
  stored while the purge runs keeps its note, or its store finds no run and leaves nothing.
- **R7 Before the database update** both commands work as before.
- **R8 No text** of a proposal is in the column or in a log entry of the store.
- **R9 Page caches.** Storing and discarding a page flush the entries tagged with it.

## Requirements of the second increment: store on waiting, discard on every end

The setting `tools.proposalWorkspace` names the workspace, 0 for none. The settings form
does not offer it.

- **R10 Off by default.** Without a named workspace the store is never called and the
  stored state of a waiting run is unchanged.
- **R11 Who asks.** Only a request with `storesProposal` is stored, and its resumed
  segments go on asking. A queued run, a run without a backend user in live, a run bound
  to an assignment scope and a turn with more than one call that needs approval store
  nothing.
- **R12 One waiting proposal per page.** An older one of the same user that still waits is
  discarded when nothing else is on the page. An approval of its card shows the card
  again, after the checks of a resume and only for a call they let through; a refusal
  stands.
- **R13 Every end discards:** refusal, by the user, by a second approver or through the
  decision queue; cancellation; failure; a lost lease; the user writing on; and the
  retention. A run that ends while its proposal is being stored leaves nothing.
- **R14 Order.** A refusal, and an approval of a call without a stored proposal, discard
  first and are then carried out. The decision stands when discarding fails; the next
  pause, the end of the run and `nrllm:agent:reap` try again.
- **R15 The reason for no preview** is kept in the state of the waiting run as a code,
  without a text of the proposal.
- **R16 No announcement.** Storing sends no write event, so no provenance and no AI label.
- **R17 Only what a decided call may do.** Before storing, the call passes the gates that
  lie between an approval and the execution, through the same methods and without a
  record. A call the run was not offered, one whose card shows a refusal or no preview, a
  gate that throws and an incomplete history store nothing. The store is fenced like any
  write.

## Requirements of the third increment: publish on approval

- **R18 Exactly the stored versions.** An approval of a stored proposal makes its versions
  live as the run's user and does not run the tool. The gates, the write fence, the audit
  step, the list of changes and the write event stay as for the tool.
- **R19 What was shown.** When a live row or a version changed since storing, nothing is
  published. The card is shown again with the reason: after a live edit with a proposal
  stored anew, after an edit of a version without one, and that version stays.
- **R20 All or nothing.** The comparison, the publication and the comparison of every live
  row with its version share one transaction. A difference, a version left behind or a
  failure takes everything back, and the answer names the cause without a text of the
  proposal. The run, the versions and the live rows are read once and locked until the
  transaction ends; the rows that were compared are the ones the result is held against.
- **R21 When it cannot be taken back,** because an extension ended the transaction or the
  commit failed, the rows decide the answer. Nothing was published only when every version
  waits and every live row is as compared. Otherwise the change is reported as live, at
  least in part, with a partial write. Rows that cannot be read are reported as unknown,
  without a statement about the write.

## Requirements before the first caller

- **R22 Not comparable.** The note names the columns its digests cover and a digest of the
  encryption key. With another key, or without a noted column, nothing is published and
  nothing discarded; the versions and the note stay until a person removed the versions.
  The same holds for what a store left that was cut off before it noted its versions.
- **R23 A new column** of a table is no edit. A proposal that waits meanwhile is published
  when the column holds the same in the version and in the live row. Otherwise the card is
  shown again.
- **R24 No mail** of the workspace is sent for storing, discarding, publishing or a
  publication that is taken back, whatever the notification settings say.
- **R25 Other extensions** see the text when it is stored; the manual says so.

## Requirements of the fourth increment: the preview

- **R26 Who opens it.** Each request asks: may this person act on the run, read the card
  and enter the workspace, and does the run wait with an unchanged stored proposal. The
  address alone opens nothing.
- **R27 One refusal.** Every other request gets status 403 with `no-store` and the same
  page, in German or English, without a reason and without anything from the request. No
  error page of the site replaces it.
- **R28 No shared cache.** A preview leaves nothing in the page cache, in `stdWrap.cache`,
  in a browser or in a proxy that a visitor gets, and it shows nothing a visitor's page
  has stored.
- **R29 No script, no foreign host.** Every response that shows the proposal workspace has
  `Content-Security-Policy: sandbox; default-src 'self' 'unsafe-inline' data:` beside the
  site's own policy, and `no-store`. That includes a response that an exception carries past
  the middlewares, and a page that a plugin ends itself.
- **R30 The card** offers the address only to a person who may open it. The link names the
  page and says that it opens a new window. A card without a preview, and one that came
  back, says why in a complete sentence with the next step, in German or English. When the
  site needs a sign-in of its own, the card says so before the click.
- **R31 Off by default.** Without a named workspace no header and no cache key changes.

## Later increments

The link on the card of the chat;
the setting, the manual and the release notes. ADR-327 holds the plan.

## Not included

- New elements, moves, deletions and records with child records other than file
  references.

## Verification

| Requirement | Evidence |
| --- | --- |
| R1 the set | `ProposalStoreTest`: a text element, an element with an image, with a translation, with both, and a page, stored and discarded by a member who is no administrator, reading every versioned table |
| R2 conditions | `ProposalStoreTest`: one case per reason |
| R3 all or nothing | `ProposalStoreTest`: a tool that throws after its write, a commit in the middle, a proposal stored at the same moment |
| R4 discard | `ProposalStoreTest`: a user who left, was disabled or lost the right; a changed version; an unreadable column; an edit just before the removal and one from a second connection during it; a hook that stops halfway |
| R5 clean-up | `ProposalStoreTest`: each state a crash can leave; a waiting run, a queued run, a run with a valid lease |
| R6 purge | `ProposalStoreTest`: a finished and a waiting run, discarded; and with a deleted workspace, a hook that refuses, another key, a cut-off store and an unreadable note, reading every table of this extension; a store between the choice and the deletion of the runs, and one during it |
| R7 before the update | `ProposalStoreTest`: the column is missing |
| R8 no text | `ProposalStoreTest`: the column and every log entry of every case |
| R9 page caches | `ProposalStoreTest`: the root line cache on the database backend |
| R10 off by default | `ProposalOnWaitTest`: no call of the store for a refusal, an approval, a cancellation and a stored decision, with four forms of an empty setting |
| R11 who asks | `ProposalOnWaitTest`: one case per caller, counting calls of the store; one case per reason |
| R12 one per page | `ProposalOnWaitTest`: replaced, asked again, refused; a colleague's, a decided one, another page and a person's version stay |
| R13 every end | `ProposalOnWaitTest`: one case per end, reading every versioned table |
| R14 order | `ProposalOnWaitTest`: the live text when a leftover is discarded; a discard that fails |
| R15 reason | `ProposalOnWaitTest`: the stored state of each case of R11 |
| R16 no announcement | `ProposalOnWaitTest`: events after storing and after the approval |
| R17 the gates | `ProposalOnWaitTest`: one case per gate and per mark of the state, counting calls of the store and governance records; an ended process has no case of its own, its check stands in the same hook as the one of a lost claim; the fence during and after storing |
| R18 exactly the versions | `ProposalPublisherTest`: a text element, an element with an image, with a translation, with both, and a page, comparing whole live rows and the history; `ProposalOnWaitTest`: by the user, a second approver and the decision queue |
| R19 what was shown | `ProposalPublisherTest`: a live edit and an edit of the version for each kind of record; `ProposalOnWaitTest`: the card after each |
| R20 all or nothing | `ProposalPublisherTest`: a hook that changes each kind of record, a file reference, one that throws, three lost rights, no transaction; an edit of each row after the comparison, from the same request and from a second connection |
| R21 not taken back | `ProposalPublisherTest`: a hook that commits before, between and after the versions; a commit that fails with the changes stored, gone and unreadable |
| R22 not comparable | `ProposalStoreTest`: a column that is gone, another key, no key, a cut-off store with and without an edit; `ProposalPublisherTest` and `ProposalOnWaitTest`: another key |
| R23 a new column | `ProposalStoreTest`: unused, used in the live record, used in the version; `ProposalPublisherTest`: the same three |
| R24 no mail | `ProposalSideEffectsTest`: every notification setting on and default recipients set, one case per step |
| R25 other extensions | `ProposalSideEffectsTest`: a hook that reads the saved record |
| R26 who opens it | `ProposalPreviewTest`: a real backend session through the whole frontend; one case per person and per state |
| R27 one refusal | `ProposalPreviewTest`: whole answers of all reasons compared; the languages; an `errorHandling` entry for 403 |
| R28 no shared cache | `ProposalPreviewTest`: visitor first and preview first, for this address, a member at work and a core preview link, on both core versions; the headers |
| R29 no script | `ProposalPreviewTest`: the header, and beside a policy of the site; a plugin that throws each kind of response, an error page of the site, and a visitor for whom the exception goes on; real requests to a plugin that ends the page, and a browser run with and without it, in the evidence |
| R30 the card | `ProposalPreviewTest`: every reason in both languages; the rendered partial |
| R31 off by default | `ProposalPreviewTest`: headers and answer without a named workspace |
| Final checks | `make gate`; GitHub matrix |
