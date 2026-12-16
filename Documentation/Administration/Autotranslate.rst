.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

==============================
Translating with autotranslate
==============================

.. _administration-autotranslate:

Page trees and records in the background
========================================

The extension
`thieleundklose/autotranslate <https://extensions.typo3.org/extension/autotranslate>`__
translates page trees and records in the background, again when the source
changes, switched per table and field in the site configuration, with news and
file references along. It translates with DeepL. nr-llm can do the translating
instead, through DeepL or the language model, with nr-llm's usage tracking and
budgets (:ref:`ADR-289 <adr-289>`). autotranslate keeps everything else: its
queue, its backend module, its context menu, its console command and its
settings.

.. _administration-autotranslate-setup:

Setup
=====

autotranslate 3.7 or later is needed. Name nr-llm's provider in its setting
``translationProviderClass``, for example in :file:`config/system/additional.php`:

.. code-block:: php
   :caption: Route autotranslate through nr-llm

   $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['autotranslate']['translationProviderClass']
       = \Netresearch\NrLlm\Integration\Autotranslate\AutotranslateProvider::class;

An installation that ran autotranslate 3.6 with the change of `autotranslate
pull request 175
<https://github.com/thieleundklose/tk-typo3-autotranslate/pull/175>`__ as a patch
used the setting ``translatorClass`` instead. autotranslate 3.7 ignores that
setting: without ``translationProviderClass`` it translates with DeepL itself,
and nr-llm sets no markers.

Which nr-llm translator does the work is the setting
:confval:`autotranslate.translator <ext-nr-llm-autotranslate-translator>` under
:guilabel:`Settings > Extension Configuration > nr_llm`: ``deepl``, ``llm`` or
the identifier of another registered translator. Empty uses the language model. The DeepL translator of
nr-llm reads its key from nr-vault, not from autotranslate's configuration.

autotranslate caches each translation for a day (its setting ``caching``, on
by default), keyed by the text, the languages and nr-llm's translator
identifier, but not by the model behind it. After changing the model, flush
the cache ``autotranslate_cache`` (:guilabel:`Admin Tools > Maintenance > Flush
TYPO3 and PHP Cache`, or ``vendor/bin/typo3 cache:flush``); until then a cached
text from the previous model is stored without asking nr-llm. Turn ``caching``
off if the model changes often.

autotranslate's console command ``autotranslate:batch:run`` reads the provider
key on the command line. Set :confval:`worker.technicalBeUserUid
<ext-nr-llm-worker-technical-be-user-uid>` to a backend user with read access to
the key, as for nr-llm's own worker. Without it, nr-vault refuses the key
unless it allows command-line access.

.. _administration-autotranslate-behaviour:

What nr-llm changes
===================

- Rich text is translated as HTML, so the markup stays.
- autotranslate shows no DeepL quota; nr-llm counts the usage, for the editor
  who started the translation in the backend, or for ``_cli_`` on the command
  line.
- A blank answer, an answer of markup without visible text for a text that
  has some, or one the model cut off at its output limit, fails the
  translation instead of being stored.
- DeepL glossaries managed by autotranslate do not apply, and neither does
  nr-llm's site glossary: autotranslate does not tell the translator which page
  a text belongs to.
- A page or content element that received machine-translated text gets
  nr-llm's AI-written marker (:ref:`administration-ai-written-records`), and,
  with b13/ai-label installed, AI Label's "AI-modified" origin with its review
  cleared, so AI Label's frontend notice shows. Both are stored with the
  translated text. A field autotranslate copies unchanged does not count.

autotranslate decides what is translated. A batch translates every configured
field again, also in an existing translation, and a change of the source
overwrites a hand correction in the changed field.
