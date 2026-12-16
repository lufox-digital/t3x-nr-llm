<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Fixtures\Provider;

use Netresearch\NrLlm\Domain\ValueObject\Decision\DecisionAnswer;
use Netresearch\NrLlm\Domain\ValueObject\Decision\DecisionQuestion;
use Netresearch\NrLlm\Domain\ValueObject\Decision\DecisionSubject;
use Netresearch\NrLlm\Domain\ValueObject\Decision\ProbabilityKind;
use Netresearch\NrLlm\Domain\ValueObject\Decision\ScoreQuestion;
use Netresearch\NrLlm\Provider\AbstractDecisionProvider;

/**
 * The decision adapter a third-party extension would ship (ADR-335). It
 * answers a score question with level 3, any other with 0.75, and sends no
 * request.
 */
final class FixtureDecisionProvider extends AbstractDecisionProvider
{
    public function getName(): string
    {
        return 'Fixture decisions';
    }

    public function getIdentifier(): string
    {
        return 'fixture_decision';
    }

    public function getDefaultModel(): string
    {
        return $this->defaultModel;
    }

    public function getAvailableModels(): array
    {
        return [];
    }

    protected function getDefaultBaseUrl(): string
    {
        return 'https://decisions.example.org/v1';
    }

    protected function sendDecision(DecisionSubject $subject, array $questions, string $model, array $options): array
    {
        $answers = [];
        foreach ($questions as $question) {
            $answers[$question->key()] = ['type' => 'noop', 'probability' => 0.75];
        }

        return ['model' => $model, 'answers' => $answers];
    }

    protected function readAnswer(DecisionQuestion $question, array $raw): DecisionAnswer
    {
        return $question instanceof ScoreQuestion
            ? DecisionAnswer::score($question->key(), 3.0)
            : DecisionAnswer::yesNo($question->key(), $this->requireNumber($question, $raw, 'probability'));
    }

    protected function probabilityKind(): ProbabilityKind
    {
        return ProbabilityKind::Distribution;
    }
}
