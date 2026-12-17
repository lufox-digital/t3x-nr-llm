.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _adr-337:

======================================================
ADR-337: The adapter base classes are extension points
======================================================

:Status: Accepted
:Date: 2026-12-17
:Amends: :ref:`ADR-127 <adr-127>` (two abstract classes join the extension points)
:Authors: Netresearch DTT GmbH

Context
=======

Since :ref:`ADR-335 <adr-335>` an extension registers an adapter type with a
class that must extend :php:`AbstractProvider`, because the registry builds
it with the inherited constructor. The manual recommends
:php:`AbstractDecisionProvider` for a model that only makes decisions. Neither
class carried an ``@api`` marker, so :ref:`ADR-127 <adr-127>` counted both as
internals that may change in a patch release.

Decision
========

Both classes are marked ``@api Extension point``. The promise covers

- their public methods,
- the methods they leave abstract, protected ones included, and
- that no new abstract method joins them within a major version.

It does not cover their other protected members, such as the HTTP helpers. An
adapter can call them, but a release may change them.

Consequences
============

- ●● An adapter in another extension knows which parts of its parent stay.
- ● The API snapshot lists both classes, so an unintended change to them fails
  the build.
- ◑ A new mandatory method in one of the classes now counts as a break of the
  API. A new capability needs an interface of its own, as streaming, tools and
  vision have.
- ◑ An adapter that calls an unpromised helper can break with a release.

Net Score: +2

Alternatives considered
=======================

**A promise for every protected member.** Rejected: :php:`AbstractProvider`
has more than 20 helpers that change with the built-in adapters.

**No marker, and a note in the manual.** Rejected: the registry requires the
class, so an extension has no supported alternative.
