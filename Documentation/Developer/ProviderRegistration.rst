.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

..  include:: /Includes.rst.txt

..  _developer-provider-registration:

================================
Registering a provider
================================

Two mechanisms pick up your provider class. Use the attribute when
you can.

Both make the provider available to calls that name its identifier. A
provider **record** in the backend selects its adapter by type instead. An
extension adds a type of its own with one more tag attribute:
:ref:`developer-provider-registration-adapter-type`.

..  _developer-provider-registration-attribute:

Preferred: the ``#[AsLlmProvider]`` attribute
==============================================

Add the attribute to any provider class that lives under the
``Netresearch\NrLlm\`` namespace. The compiler pass auto-tags the
service, keeps its visibility unchanged, and registers it with
:php:`LlmServiceManager` in priority order:

..  code-block:: php
    :caption: Classes/Provider/MyProvider.php

    use Netresearch\NrLlm\Attribute\AsLlmProvider;
    use Netresearch\NrLlm\Provider\AbstractProvider;

    #[AsLlmProvider(priority: 85)]
    final class MyProvider extends AbstractProvider
    {
        public function getIdentifier(): string
        {
            return 'my-provider';
        }

        public function getName(): string
        {
            return 'My LLM Service';
        }

        // ... chatCompletion(), embeddings(), supportsFeature()
    }

Priority is an ordering hint only. Providers are still resolved by
their ``getIdentifier()`` at runtime. Use distinct identifiers: priority does
not select a winner for duplicate identifiers. The registry replaces an
existing entry when another provider is registered under the same identifier.

..  note::
    The attribute scan is scoped to the ``Netresearch\NrLlm\``
    namespace to keep container-build reflection bounded.
    Third-party extensions shipping providers outside that namespace
    must continue to use the yaml-tagging path described below.

..  _developer-provider-registration-yaml:

Third-party fallback: yaml tagging
==================================

Extensions that sit outside the ``Netresearch\NrLlm\`` namespace
still work via the original mechanism — declare a service with the
``nr_llm.provider`` tag:

..  code-block:: yaml
    :caption: EXT:my_ext/Configuration/Services.yaml

    services:
      Acme\MyExt\Provider\AcmeProvider:
        autowire: true
        tags:
          - name: nr_llm.provider
            priority: 85

When both yaml tagging AND the attribute are present on the same
service, the yaml wins (the attribute pass skips already-tagged
services). Treat this as an override hook rather than an additive
mechanism.

..  _developer-provider-registration-adapter-type:

An adapter type for provider records
====================================

Every call that runs on an LLM configuration goes through a provider record,
and the record's adapter type decides which class serves it. Decisions
(:ref:`api-decision-service`) are always such calls. Name your type in
the ``adapter_type`` attribute of the same tag (:ref:`adr-335`):

..  code-block:: yaml
    :caption: EXT:my_ext/Configuration/Services.yaml

    services:
      Acme\MyExt\Provider\AcmeDecisionProvider:
        autowire: true
        tags:
          - name: nr_llm.provider
            priority: 50
            adapter_type: acme_decisions

After the container is rebuilt, the provider form offers
``acme_decisions``, and a record with this type is served by your class.

The type
    starts with a lower-case letter and holds at most 50 lower-case letters,
    digits, ``_`` or ``-``. Use the string your ``getIdentifier()`` returns,
    so that telemetry and responses name the provider alike. A type nr_llm
    ships cannot be taken, nor can a name it uses otherwise (``claude``,
    ``dall-e``, ``deepl``, ``fal``, ``tts``, ``whisper``), and two services cannot
    share one.

The class
    extends :php:`AbstractProvider`, or :php:`AbstractDecisionProvider` for a
    model that makes decisions only. Their public and abstract methods are
    stable, their other protected members can change with a release
    (:ref:`adr-337`). Keep the inherited constructor: nr_llm
    builds one instance per provider record with its arguments. Arguments,
    method calls and decorators of your service definition do not apply to
    these instances. ``getIdentifier()`` must return a name of your own, also
    in a class that extends a built-in adapter. The tag registers the class
    under that identifier too, where a name nr_llm uses would replace the
    built-in adapter.

Errors
    in the type or the class stop the container build with a message that
    names the service.

The endpoint
    of a record may stay empty. The ``getDefaultBaseUrl()`` of your class
    applies then. A default inherited from a built-in adapter does not, because
    the record's key would go to that vendor's host. Enter an endpoint in
    a record of such a type. Without one, the calls of most built-in adapters
    have no host and fail.

The label
    in the form is the type itself. For a readable one, add the select item
    in a TCA override:

    ..  code-block:: php
        :caption: EXT:my_ext/Configuration/TCA/Overrides/tx_nrllm_provider.php

        use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

        ExtensionManagementUtility::addTcaSelectItem(
            'tx_nrllm_provider',
            'adapter_type',
            ['label' => 'Acme decisions', 'value' => 'acme_decisions'],
        );

Several types can share one class: repeat the tag with another
``adapter_type``. Usage is booked per type.

..  warning::
    Remove or change the provider records before you uninstall the extension.
    A record whose type is no longer registered is served by the
    OpenAI-compatible adapter, with a warning in the log.

..  _developer-provider-registration-interfaces:

Capability interfaces
=====================

Priority governs registration order only; it says nothing about
what a provider can do. Capabilities are advertised by implementing
the relevant interface from :php:`Netresearch\NrLlm\Provider\Contract`:

-   :php:`VisionCapableInterface` — image analysis
-   :php:`StreamingCapableInterface` — SSE streaming
-   :php:`ToolCapableInterface` — function / tool calling
-   :php:`DocumentCapableInterface` — PDF / structured document input
-   :php:`DecisionCapableInterface` — typed subject/question decisions

:php:`LlmServiceManager` dispatches to a provider only when the
caller's requested operation matches a capability the provider
actually advertises. A provider that doesn't implement
:php:`VisionCapableInterface` can never be asked to describe an
image, regardless of priority. See :ref:`adr-022` for the
attribute-discovery design decision and the Symfony
``registerAttributeForAutoconfiguration`` alternative we evaluated.
