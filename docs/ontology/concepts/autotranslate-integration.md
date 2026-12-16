---
# SPDX-License-Identifier: GPL-2.0-or-later
# SPDX-FileCopyrightText: Lufox Digital GmbH
type: Concept
title: "Autotranslate integration"
description: "The provider and translator classes that let EXT:autotranslate translate through the LLM service instead of DeepL."
status: draft
timestamp: 2026-12-16
---

# Definition

The autotranslate integration connects the extension EXT:autotranslate to nr-llm. autotranslate 3.7 and later uses the provider class that its setting `translationProviderClass` names. The provider hands the texts to a translator class, which a patched autotranslate 3.6 names directly in `translatorClass`. The translator class extends the DeepL translator class, but never reaches DeepL: it passes the texts to the translation service of nr-llm, which uses the translator named in `autotranslate.translator` or, when that is empty, the language model.

# Neighbours

Generated from the relation tables by `check-ontology.py --write-diagrams`. A solid arrow is an asserted relation, a dotted arrow a hypothesis; a slanted box is a file of the repository.

```mermaid
flowchart LR
  c["Autotranslate integration"]
  n1[/"Classes/Integration/Autotranslate/AutotranslateProvider.php"/]
  n2[/"Classes/Integration/Autotranslate/AutotranslateTranslator.php"/]
  n3["Public API"]
  n4["LLM service"]
  n5[/"Tests/Unit/Integration/Autotranslate/AutotranslateProviderTest.php"/]
  n6[/"Tests/Unit/Integration/Autotranslate/AutotranslateTranslatorTest.php"/]
  c -->|"implementedBy"| n1
  c -->|"implementedBy"| n2
  c -->|"partOf"| n3
  c -->|"uses"| n4
  c -->|"verifiedBy"| n5
  c -->|"verifiedBy"| n6
  classDef focus fill:#2563EB,stroke:#15171C,color:#ffffff
  class c focus
```

# Relations

| Relation | Target | Evidence file | Evidence text | Status |
|---|---|---|---|---|
| `uses` | [LLM service](llm-service.md) | `Classes/Integration/Autotranslate/AutotranslateTranslator.php` | `private readonly TranslationServiceInterface $translationService,` | asserted |
| `partOf` | [Public API](public-api.md) | `Tests/Unit/Api/api-surface.txt` | `Netresearch\NrLlm\Integration\Autotranslate\AutotranslateTranslator (final class)` | asserted |
| `implementedBy` | `Classes/Integration/Autotranslate/AutotranslateTranslator.php` | `Classes/Integration/Autotranslate/AutotranslateTranslator.php` | `final class AutotranslateTranslator extends Translator` | asserted |
| `implementedBy` | `Classes/Integration/Autotranslate/AutotranslateProvider.php` | `Classes/Integration/Autotranslate/AutotranslateProvider.php` | `final readonly class AutotranslateProvider implements TranslationProviderInterface` | asserted |
| `verifiedBy` | `Tests/Unit/Integration/Autotranslate/AutotranslateProviderTest.php` | `Tests/Unit/Integration/Autotranslate/AutotranslateProviderTest.php` | `class AutotranslateProviderTest` | asserted |
| `verifiedBy` | `Tests/Unit/Integration/Autotranslate/AutotranslateTranslatorTest.php` | `Tests/Unit/Integration/Autotranslate/AutotranslateTranslatorTest.php` | `class AutotranslateTranslatorTest` | asserted |

# Notes

- Both class names are part of the public API because they are configuration values of autotranslate.
