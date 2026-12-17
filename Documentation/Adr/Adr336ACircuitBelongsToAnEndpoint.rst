.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _adr-336:

=========================================
ADR-336: A circuit belongs to an endpoint
=========================================

:Status: Accepted
:Date: 2026-12-17
:Amends: :ref:`ADR-063 <adr-063>` (the circuit key holds the endpoint)
:Authors: Netresearch DTT GmbH

Context
=======

:ref:`ADR-063 <adr-063>` keeps one circuit per provider, and the key was the
adapter type of the provider record. The reason given was that the provider is
unhealthy, not the record. That holds while one adapter type means one
service.

It does not hold for a type that many services share. Two records of the type
``custom`` can name two unrelated gateways, two ``azure_openai`` records two
resources, two ``ollama`` records two machines. With the default settings, five
failed calls to the first one stopped every call to the second one for 30
seconds. A fallback from the first to the second failed as well, because the
second was behind the same open circuit.

Decision
========

**1. The key is the adapter type and the endpoint.** :php:`CircuitKey` builds
it from the provider record. Records on the same endpoint still share one
circuit, so the reason ADR-063 gave is kept.

**2. The default endpoint keeps the adapter type as its key.** A record that
leaves the endpoint empty and one that writes the default out are the same
service. This holds for the built-in types. The default of a type that an
extension registers (:ref:`adr-335`) is known to its adapter only, so a record
that writes it out has a circuit of its own.

**3. The endpoint enters the key as a hash.** An operator can put a credential
into the URL, and the store logs the key when the cache fails.
:php:`CircuitOpenException::$provider` keeps naming the adapter type.

**4. The health score stays per adapter type.** It is computed from the
telemetry log, which records the adapter type and no endpoint. The backend
table keeps one row per adapter type and lists each circuit in it, with the
names of its records when there is more than one.

Calls without a provider record keep their key: the provider string of a
specialized service, or the identifier of an ad-hoc call.

Consequences
============

- ●● A service that is down no longer blocks another one behind the same
  adapter type, and a fallback between the two works.
- ◑ Two records with different API keys on one endpoint still share a circuit,
  so a rate limit on one key also pauses the other.
- ◑ With ``health.reorderFallback`` switched on, two services of one adapter
  type still have the same score.

Net Score: +1

Alternatives considered
=======================

**One circuit per provider record.** Rejected: ten records on one endpoint that
is down would each need five failures before calls stop.

**The endpoint in the telemetry log, and a score per endpoint.** Not done here:
it needs a new column and changes what the health table compares.
