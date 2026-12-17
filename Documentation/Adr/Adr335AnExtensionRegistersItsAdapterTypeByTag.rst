.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Netresearch DTT GmbH

.. include:: /Includes.rst.txt

.. _adr-335:

=======================================================
ADR-335: An extension registers its adapter type by tag
=======================================================

:Status: Accepted
:Date: 2026-12-16
:Amends: :ref:`ADR-022 <adr-022>` (the ``nr_llm.provider`` tag takes an optional ``adapter_type``)
:Authors: Netresearch DTT GmbH

Context
=======

:php:`DecisionCapableInterface` is an extension point, and the manual told
third parties to implement it and to "register the adapter type". No supported
way to do that existed. Two registries hold adapters:

* The ``nr_llm.provider`` tag fills the keyed registry. It serves calls that
  name a provider's identifier.
* :php:`ProviderAdapterRegistry` maps the adapter type of a provider record to
  a class. It serves every call that runs on an LLM configuration, and a
  decision is always such a call.

The second map held the built-in types. Its constructor accepted more, but
nothing in the container filled that argument and no page described it. A
record with any other type fell back to the OpenAI adapter, so a tagged
decision adapter was refused with "Provider "openai" cannot make decisions".
The provider form did not offer the type either.

Decision
========

**1. The existing tag carries the type.** ``nr_llm.provider`` takes an
optional ``adapter_type``. :php:`ProviderCompilerPass` collects the types at
container build and sets the registry's ``$registeredTypes`` argument. The
registry keeps no public mutator. The argument stands apart from
``$adapterOverrides``, so a map a site passes there stays as it is, in whatever
form, and its entries win. A tag without the attribute behaves as before.

**2. An unusable registration stops the container build.** That is a type that
does not match ``^[a-z][a-z0-9_-]{0,49}$``, a type nr_llm ships, another name it
uses (``claude`` or a specialized service such as ``deepl``), a type two
services claim, or a class the registry cannot build: one that does not extend
:php:`AbstractProvider`, is abstract or has a constructor of its own. At runtime
such a record would fail or send its request through another adapter. With the
name of a specialized service, the two would share a circuit and a health
score. A class whose ``getIdentifier()`` returns one of these names is refused
too: the tag also fills the keyed registry, where the class would replace the
built-in adapter and receive its key.

**3. The provider form lists registered types.** An ``itemsProcFunc`` adds
those the TCA does not list. A built-in type a site removed from the TCA stays
removed. The label is the type; an extension adds a
readable one through a TCA override.

**4. An empty endpoint means the adapter's default.** For a registered type the
registry leaves the base URL out, so ``getDefaultBaseUrl()`` applies. Built-in
types keep the default of their enum case. An unknown type, and a registered
type whose class inherits the default of a built-in adapter, keep the empty
URL: that default would send the record's key to a host the record does not
name.

The registry's constructor takes one more optional argument at its end. No other
signature and no :php:`AdapterType` case changes.

Consequences
============

- ●● A third-party adapter serves provider records, decisions included.
- ● A collision or a typo in the type shows at deployment, with the service
  named.
- ◑ The adapter is built with the inherited constructor. Arguments of the
  service definition reach only the instance in the keyed registry.
- ◑ Once the extension is gone, its records fall back to the OpenAI adapter
  with a logged warning, as any unknown type did before.
- ◑ The backend recognizes a reasoning model by a fixed list of built-in types.
  A registered type whose class extends :php:`OpenAiProvider` is not on it, so
  its cost estimate can be too low, and the configuration form offers
  parameters the model does not take.
- ◑ Usage is booked under the adapter's identifier, and the provider list reads
  it by adapter type. Where the two differ, the list shows no figures.
- ◑ The setup wizard does not detect registered types, and model discovery
  returns its generic placeholder for them.

Net Score: +1.5

Alternatives considered
=======================

**Document the constructor argument.** Rejected: one ``arguments:`` entry
replaces another, so two extensions could not both register a type, and an
override of the service definition can lose the retry counter
(:ref:`ADR-174 <adr-174>`).

**A separate tag.** Rejected: an adapter would carry two tags for one fact, and
forgetting the second one is the defect this record removes.

**A new method on the registry interface.** Rejected: it breaks implementers of
an ``@api`` interface and brings back runtime mutation.
