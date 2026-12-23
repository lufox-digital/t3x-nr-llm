#!/usr/bin/env php
<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

/*
 * Refuse a workflow job that defines its own steps, and a call of the shared
 * ci.yml that can skip a required matrix cell (see SKIPPING_INPUTS).
 *
 * This repository's CI is delegated: every workflow calls a shared
 * `netresearch/*` reusable workflow, and the pinning, hardening and security
 * review of the actions those run happen once, in that shared repository, for
 * all thirty callers.
 *
 * A job with local `steps:` opts out of that. It has to carry its own action
 * pins, and getting them wrong does not read like a normal check failure: the
 * org and the repo both set `sha_pinning_required`, so a tag ref kills the run
 * at `Set up job` — before any step executes, so the log shows no step output —
 * and zizmor, Opengrep, CodeQL and SonarCloud then each flag the same lines. On
 * 2026-08-11 that cost six red checks for one mistake, none of them naming the
 * cause. Repo-specific checks belong in the shared workflow's `repo-checks` job
 * (`run-repo-checks: true` plus a `ci:test:repo` composer script).
 *
 * ONE exception, named explicitly rather than pattern-matched: the aggregate
 * gate in `checks.yml`. It evaluates the results of the other jobs, which a
 * reusable-workflow call cannot do.
 *
 * Uses `yq` when available because a job's shape is a nested key; falls back to
 * refusing to guess rather than to a regex.
 */

$root  = dirname(__DIR__, 2);
$files = glob($root . '/.github/workflows/*.y{a,}ml', GLOB_BRACE) ?: [];

if ($files === []) {
    exit(0);
}

exec('command -v yq', $out, $noYq);
if ($noYq !== 0) {
    fwrite(STDERR, "check-workflow-ownership: yq is required and was not found; skipping rather than guessing.\n");
    exit(0);
}

/** Jobs allowed to define their own steps, and why. */
const ALLOWED = [
    // gate: reads the other jobs' results; cannot be a reusable-workflow call.
    // supersede: part of the typo3-extension template, which keeps checks.yml
    // byte-identical across extensions (netresearch/.github#593); it cancels
    // this pull request's earlier Checks runs and scans nothing.
    'checks.yml' => ['gate', 'supersede'],
];

/**
 * Inputs of the shared ci.yml that skip its jobs on some pull requests. The
 * ruleset requires matrix cells by name, for example
 * "ci-functional-mariadb / Functional Tests (8.4, ^14.3)". A skipped matrix job
 * is never expanded: it reports "Functional Tests", the required name stays
 * missing, and the pull request cannot merge.
 */
const SKIPPING_INPUTS = ['skip-runner-pin-only', 'skip-paths'];

$problems = [];
$skipping = [];

foreach ($files as $file) {
    $name = basename($file);
    $cmd  = sprintf('yq -r %s %s 2>/dev/null', escapeshellarg('.jobs | to_entries[] | select(.value.steps) | .key'), escapeshellarg($file));
    $jobs = array_filter(array_map('trim', explode("\n", (string) shell_exec($cmd))));

    foreach ($jobs as $job) {
        if (in_array($job, ALLOWED[$name] ?? [], true)) {
            continue;
        }

        $problems[] = sprintf('  %s: job "%s"', $name, $job);
    }

    foreach (SKIPPING_INPUTS as $input) {
        $query = sprintf('.jobs | to_entries[] | select(.value.with["%s"]) | .key', $input);
        $cmd   = sprintf('yq -r %s %s 2>/dev/null', escapeshellarg($query), escapeshellarg($file));

        foreach (array_filter(array_map('trim', explode("\n", (string) shell_exec($cmd)))) as $job) {
            $skipping[] = sprintf('  %s: job "%s" sets %s', $name, $job, $input);
        }
    }
}

if ($skipping !== []) {
    fwrite(STDERR, sprintf(
        "These calls can skip a matrix job whose cells are required checks:\n\n%s\n\n"
        . "A skipped matrix job reports its name without the matrix values, so the\n"
        . "required check never arrives and the pull request cannot merge. Remove the\n"
        . "input. Once the ruleset no longer requires the cells, change SKIPPING_INPUTS\n"
        . "in this script instead.\n",
        implode("\n", $skipping),
    ));
}

if ($problems === []) {
    exit($skipping === [] ? 0 : 1);
}

fwrite(STDERR, sprintf(
    "These workflow jobs define their own steps:\n\n%s\n\n"
    . "This repository delegates its CI to shared netresearch/* reusable workflows,\n"
    . "so action pinning, runner hardening and security review happen once there for\n"
    . "every caller. A local job opts out of all three, and a wrong pin does not fail\n"
    . "like a normal check: the run dies at `Set up job` before any step executes and\n"
    . "four scanners then flag the same lines.\n\n"
    . "For a repo-specific check, use the shared workflow instead:\n\n"
    . "  ci.yml:  run-repo-checks: true\n"
    . "  composer.json:  \"ci:test:repo\": \"...\"\n\n"
    . "If a job genuinely cannot be a reusable-workflow call — the aggregate gate is\n"
    . "the one case — add it to ALLOWED in this script with the reason.\n",
    implode("\n", $problems),
));

exit(1);
