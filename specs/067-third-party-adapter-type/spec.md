<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Netresearch DTT GmbH -->
# An extension registers an adapter type for provider records

Governing decision: ADR-335. The manual told third parties to implement
`DecisionCapableInterface` and to "register the adapter type", but a tagged
adapter reached only calls that name a provider identifier. A provider record
with the extension's type was served by the OpenAI adapter.

## Requirements

- **R1 Registration.** The `nr_llm.provider` tag takes an optional
  `adapter_type`. A provider record with that type is served by the tagged
  class on every configuration-based call. One service can carry several tags
  with different types.
- **R2 Compatibility.** A tag without `adapter_type` behaves as before. The
  registry's constructor takes one more optional argument at its end; no other
  `@api` signature and no `AdapterType` case changes. The registry keeps its
  autowired retry counter. A map the site set as `$adapterOverrides` of the
  registry's service stays, and its entries win.
- **R3 Refusals.** The container build stops, naming the service, for a type
  that does not start with a lower-case letter or holds more than 50
  lower-case letters, digits, `_` or `-`; for a type nr_llm ships or another
  name it uses (`claude`, the specialized services); for a type registered
  twice; and for a class that does not extend `AbstractProvider`, is abstract,
  has a constructor of its own or returns such a name from `getIdentifier()`.
- **R4 Backend.** The provider form offers each registered type once, and a
  save keeps it. A TCA item the extension adds itself is not repeated, and a
  built-in type a site removed from the TCA stays removed.
- **R5 Default endpoint.** A record with a registered type and an empty
  endpoint uses the adapter's `getDefaultBaseUrl()`. An unknown type,
  `custom` and a registered type that inherits the default of a built-in
  adapter keep an empty base URL.
- **R6 Documentation.** The manual shows the tag, and the shown tag is
  accepted by the compiler pass.

## Not included

- A label in the tag. The type is the label unless the extension adds a TCA
  item.
- Replacing a built-in adapter by tag.
- The reasoning floor of the cost estimate and the parameter limits of the
  configuration form for a registered type whose class extends
  `OpenAiProvider`.
- Usage figures per type in the provider list for types that share a class.
- Detection in the setup wizard and model discovery for registered types.
- A change of the fallback for unknown types.
- An `@api` promise for `AbstractProvider` and `AbstractDecisionProvider`.

## Verification

| Requirement | Evidence |
| --- | --- |
| R1 registration | functional test with a fixture extension: `DecisionService` and the model test of the backend, on a record saved through DataHandler, are answered by the fixture adapter; unit test: two tags on one service |
| R2 compatibility | unit test: a tag without the attribute leaves the registry definition untouched; functional test: the registry holds the shared retry counter while a type is registered; unit tests: the pass leaves a map set by the site alone, and its entries win; API surface snapshot: one optional constructor argument added |
| R3 refusals | unit test per refusal, with its exception code |
| R4 backend | functional test on the TCA `itemsProcFunc` with object and array items and on the DataHandler save |
| R5 default endpoint | unit tests for a registered type, an inherited default, an unknown type and `custom` |
| R6 documentation | unit test that feeds the manual's tag to the compiler pass |
| Final checks | `make gate`; GitHub matrix |
