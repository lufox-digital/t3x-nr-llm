<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# A proposal is stored as workspace versions before its approval

Governing decision: ADR-327. An approver is to see the page with the proposed change
before it goes live. The proposal becomes a set of versions in a workspace an
administrator names; the approval publishes exactly that set. The first stage covers
field changes by `update_content_element` and `update_page_metadata` in live chats.

## Requirements of the first increment: store and discard

Nothing calls the store in this increment. The clean-up command and the privacy purge
already discard.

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
  user cannot. Versions a person changed are kept and the column is cleared.
  After a store that was cut off, only versions of the record, of its translations and
  of the file references of both are discarded.
- **R5 Clean-up.** `nrllm:agent:reap` discards for ended runs. It leaves runs alone that
  wait, are queued or are running.
- **R6 Purge.** `nrllm:privacy:purge` discards before it deletes a run, finished or not,
  and keeps a run whose proposal it could not discard.
- **R7 Before the database update** both commands work as before.
- **R8 No text** of a proposal is in the column or in a log entry of the store.
- **R9 Page caches.** Storing and discarding a page flush the entries tagged with it.

## Later increments

Storing when a run waits and discarding when it is refused or ends; publishing on
approval; the preview address; the link on the card; the setting, the manual and the
release notes. ADR-327 holds the plan.

## Not included

- New elements, moves, deletions and records with child records other than file
  references.
- Replacing the older waiting proposal of the same user. It needs the caller.

## Verification

| Requirement | Evidence |
| --- | --- |
| R1 the set | `ProposalStoreTest`: a text element, an element with an image, with a translation, with both, and a page, stored and discarded by a member who is no administrator, reading every versioned table |
| R2 conditions | `ProposalStoreTest`: one case per reason |
| R3 all or nothing | `ProposalStoreTest`: a tool that throws after its write, a commit in the middle, a proposal stored at the same moment |
| R4 discard | `ProposalStoreTest`: a user who left, was disabled or lost the right; a changed version; an unreadable column; a cut-off store beside a person's version |
| R5 clean-up | `ProposalStoreTest`: each state a crash can leave; a waiting run, a queued run, a run with a valid lease |
| R6 purge | `ProposalStoreTest`: a finished and a waiting run, discarded and not discardable |
| R7 before the update | `ProposalStoreTest`: the column is dropped |
| R8 no text | `ProposalStoreTest`: the column and every log entry of every case |
| R9 page caches | `ProposalStoreTest`: the root line cache on the database backend |
| Final checks | `make gate`; GitHub matrix |
