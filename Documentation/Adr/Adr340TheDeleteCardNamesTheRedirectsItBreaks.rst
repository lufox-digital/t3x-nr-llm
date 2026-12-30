.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-340:

======================================================
ADR-340: The delete card names the redirects it breaks
======================================================

:Status: Accepted
:Date: 2026-12-30
:Amends: :ref:`ADR-213 <adr-213>` (``delete_record`` reads redirects for its
    card)
:Authors: Lufox Digital GmbH

Context
=======

The approval card of ``delete_record`` lists what a delete takes along and what
still points at the page (:ref:`ADR-198 <adr-198>`). :ref:`ADR-213 <adr-213>`
kept that list to what the tool already read, so the card said nothing about
redirects. The editorial guidelines for the assistant ask for them (rules 19,
25 and 27). TYPO3 creates a redirect on each change of a slug, so many pages
have some. After the delete such an address leads to no page.

The reference index does not answer the question. TYPO3 before 13.4.25 inserts
the redirect of a changed slug without an index entry.

Two people read the card. It is written for the user of the run and stored,
and an approver may open it later (:ref:`ADR-136 <adr-136>`). A source path or
a host of another site is nothing an editor may see by way of a card.

Decision
========

**One line, only when a redirect is affected.** It says how many redirects lose
their target and names their addresses, up to ten, then how many more there
are. Affected are redirects to the page, to its translations and to every page
of its branch. A delete of one translation affects the redirects to that
translation, which TYPO3 stores as a link to the page in the default language
with a ``_language`` parameter. Its line says that the addresses no longer lead
there. Whether they lead to another language or to no page is up to the site.

The line reads ``sys_redirect`` itself. A disabled redirect sends nobody
anywhere and is left out. Start and stop times are not asked, because an answer
that depends on the clock makes an approval stale (:ref:`ADR-184 <adr-184>`).
QR codes and short URLs of TYPO3 14 are redirects too and are named.

**A named redirect is not counted a second time** among the references from
other records.

**The rule of the redirects module, for the user of the run.** An
administrator sees every redirect. Anybody else needs the right to read
``sys_redirect`` and sees the redirects for every host and for the hosts of
their sites. That is a site which holds one of their web mounts and, from TYPO3
14.3.13 on, a site below one. Core has this rule since TYPO3 13.4.23 and asks
it for the backend user of the request, so :php:`PageRedirectReader` asks it again for an explicit user
(:ref:`ADR-083 <adr-083>`). :ref:`ADR-257 <adr-257>` declined that for the
redirect writers, because core's own hook asks the other user during a write.
Nothing is written here. A user without the right gets no line, and the card
does not say that something is missing. The number of references from other
records is there as before and names no table.

**The redirects on the card are stored as its plan**
(:php:`PreviewPlanInterface`, :ref:`ADR-305 <adr-305>`): the uid, the source
host and the source path of each. Two questions use it:

- When the run resumes, a changed plan brings the card back, also when the
  change is behind the cut of the list.
- A person who did not start the run sees the lines only when they may see
  redirects for every host in the plan. Otherwise the card says that the
  preview is not shown, because it describes a record they hold no permission
  on. It does not say which.

Consequences
============

● An editor reads which addresses stop working before the page is gone, and can
set a new target first.

◐ A delete of a page or an element that waits for its approval during the
upgrade is shown once more, because its stored card has no plan. Until then,
only the person who started the run sees its lines.

◐ A redirect whose target is an address (``https://…`` or ``/path``) is not
named. Only a link to a page says which page it means. For a translation, a
language that somebody typed into the parameter field of the link is not read:
before TYPO3 14.3.13 that field counts for some redirects only.

◐ In two cases the redirects module shows an editor more than the card. Before
TYPO3 13.4.23 the module shows the redirects of every host. From 14.3.11 on it
shows those for the hosts of every base variant of a site, whereas the card
names those for the host of the current variant.

Alternatives considered
=======================

- **The reference index as the source.** Rejected: it misses the redirects that
  TYPO3 before 13.4.25 creates itself.
- **The line for administrators only**, as the redirect tools of
  :ref:`ADR-257 <adr-257>`. Rejected: editors delete pages, and the redirects
  module shows them these redirects.
- **Withhold the card from everybody who may not see some redirect of the
  page.** Rejected: many pages have redirects, and a card that names none would
  be withheld too.
