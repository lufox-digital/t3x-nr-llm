<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Domain\Enum;

/**
 * Why a proposal was not stored in the proposal workspace, or why a stored one
 * cannot be published and its card is shown again (ADR-327).
 *
 * @internal not part of the @api surface; may change without notice (ADR-127)
 */
enum ProposalRefusal: string
{
    // The tool is none whose proposals are stored.
    case TOOL = 'tool';
    // The database update that adds the column has not run.
    case COLUMN = 'column';
    // EXT:workspaces or the named workspace is missing.
    case WORKSPACE = 'workspace';
    // The workspace also publishes from other stages than its publish stage.
    case PUBLISH_STAGE = 'publish_stage';
    // The run's user is gone or may not work in the workspace.
    case MEMBER = 'member';
    // Only an owner can move a version past the workspace's own stages.
    case CUSTOM_STAGES = 'custom_stages';
    // The run's user may not publish from the workspace.
    case PUBLISH_RIGHT = 'publish_right';
    // The live record is not there.
    case RECORD = 'record';
    // The workspace already holds something on the page.
    case PAGE_OCCUPIED = 'page_occupied';
    // No single transaction covers the tables of a write.
    case DATABASE = 'database';
    // The tool refused, or a value did not take.
    case NOT_TAKEN = 'not_taken';
    // Core made a version a proposal does not expect.
    case UNEXPECTED_VERSION = 'unexpected_version';
    // The record has file references, and the user may not change any.
    case FILE_REFERENCES = 'file_references';
    // The run does not work in live, or nobody recorded where it works.
    case NOT_LIVE = 'not_live';
    // The run is bound to an assignment scope.
    case ASSIGNMENT_SCOPE = 'assignment_scope';
    // More than one call of the turn waits for the approval.
    case SEVERAL_CALLS = 'several_calls';
    // The run was not offered the tool, the card shows no preview of the call,
    // or a gate a decided call passes refuses it.
    case CALL_REFUSED = 'call_refused';
    // A newer proposal took the place of the stored one.
    case REPLACED = 'replaced';
    // The live record or one of its file references changed since storing.
    case LIVE_CHANGED = 'live_changed';
    // A person changed or removed one of the stored versions.
    case VERSION_CHANGED = 'version_changed';
    // A digest says nothing any more: the encryption key changed, or a column is gone.
    case NOT_COMPARABLE = 'not_comparable';
    // Storing failed; the log names the exception class.
    case FAILED = 'failed';
}
