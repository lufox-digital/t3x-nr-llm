<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Netresearch DTT GmbH -->
# Evidence for ADR-327: a proposal is seen before it is approved

ADR-327 names no line numbers, because a record outlives them. This file holds
them, each pinned to a commit or tag, so they do not move. Read and measured on
2026-12-31.

- **read**: the code says so at the named place. Nothing was run.
- **measured**: a throw-away functional test ran it on TYPO3 13.4.42, 14.3.12 and
  14.3.14, PHP 8.5, SQLite, with EXT:workspaces, EXT:fluid_styled_content and
  EXT:seo. The three versions agree unless a line says otherwise.

This extension was read at `962bc1fe05cc`, nr_mcp_agent at `2f8d9777bf22`. The
prototype is not kept in this repository; what it did is described with each
result.

## The approval today

- read: the scan over the turn's calls suspends before any of them runs:
  [ToolLoopService.php:941](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L941), [ToolLoopService.php:978](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L978).
- read: the suspension makes the preview lines and stores them with the state:
  [ToolLoopService.php:1746](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L1746), [ToolLoopService.php:1778](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L1778), [ToolLoopService.php:3164](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L3164).
- read: the resume compares the cards of the whole turn before a call runs, and
  suspends again on a difference: [ToolLoopService.php:2290](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L2290), [ToolLoopService.php:2333](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L2333). Lines and the
  stored plan are compared: [ApprovalPreviewComparator.php:109](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ApprovalPreviewComparator.php#L109), [PreviewPlanInterface.php:35](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/PreviewPlanInterface.php#L35).
- read: approved calls run after that: [ToolLoopService.php:2448](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L2448).
- read: the approver gate and the second approver:
  [ResumeCoordinator.php:590](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L590), [ResumeCoordinator.php:292](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L292).
- read: the two writers bind the whole value of a changed field:
  [WritesThroughDataHandlerTrait.php:544](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/WritesThroughDataHandlerTrait.php#L544), used by
  [UpdateContentElementTool.php:230](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/UpdateContentElementTool.php#L230) and
  [UpdatePageMetadataTool.php:352](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/UpdatePageMetadataTool.php#L352).
- measured: after an edit of `subheader` the card of a call that sets `header` is
  unchanged; after an edit of `header` it differs. The approval keeps the edited
  `subheader`.
- read: the provenance event is dispatched after a write:
  [ToolLoopService.php:3807](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L3807).

## How a waiting run ends

- read: approval or denial in the request [ResumeCoordinator.php:230](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L230), by the worker
  [ResumeCoordinator.php:1132](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L1132), worker cannot act [ResumeCoordinator.php:1226](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L1226).
- read: cancelled [AgentRuntime.php:399](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRuntime.php#L399), [AgentRuntime.php:420](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRuntime.php#L420), process ended
  [AgentRuntime.php:465](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRuntime.php#L465), four-eyes stop of a process [ResumeCoordinator.php:447](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L447).
- read: state unreadable after the claim [ResumeCoordinator.php:1440](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/ResumeCoordinator.php#L1440), resume guard refuses
  [AgentRunExecutor.php:363](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRunExecutor.php#L363), suspension not stored [AgentRunExecutor.php:973](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRunExecutor.php#L973).
- read: a crashed resume has no stored request and is dead-lettered:
  [ReapStaleAgentRunsCommand.php:122](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Command/ReapStaleAgentRunsCommand.php#L122), [AgentRunRepository.php:927](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunRepository.php#L927).
- read: settling clears the suspended state: [AgentRunRepository.php:473](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunRepository.php#L473),
  [AgentRunRepository.php:513](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunRepository.php#L513).
- read: the privacy purge deletes waiting runs, after 30 days by default:
  [PurgePrivacyDataCommand.php:119](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Command/PurgePrivacyDataCommand.php#L119), [AgentRunRepository.php:1302](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunRepository.php#L1302),
  [ext_conf_template.txt:340](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/ext_conf_template.txt#L340), [ext_conf_template.txt:349](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/ext_conf_template.txt#L349).
- read: an ordinary chat leaves the run waiting when a new message comes:
  [ChatService.php:1075](https://github.com/lufox-digital/t3x-nr-mcp-agent/blob/2f8d9777bf22aea64f4733223c8232d5fff68aba/Classes/Service/ChatService.php#L1075).

## One version per record

- read: an existing version is changed in place:
  [DataHandler.php:912 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L912), [:931 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L931).
- measured: `update_content_element` twice in one workspace, first `header`, then
  `subheader`: one version row with both values.
- measured: one call made one version, two `sys_history` and two `sys_log` rows,
  and left the live row as it was.
- read: core discards the versions of a live record that is deleted:
  [DataHandler.php:5391 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L5391), [:5499 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L5499).
- read: `delete_record` refuses a record with a draft in any workspace:
  [DeleteRecordTool.php:640](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/DeleteRecordTool.php#L640).

## Publishing

- read: `version_swap()` [DataHandlerHook.php:336 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L336), [:270 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L270); the kept fields
  [DataHandlerHook.php:412 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L412), [:346 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L346); the write over the live row [DataHandlerHook.php:473 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L473), [:407 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L407).
- measured: published alone while another version waited, the live row equals the
  version except for `uid`, `crdate`, `t3ver_oid` and `t3ver_wsid`; the other
  version stayed.
- measured: `header` staged, then `subheader` edited live, then published: the live
  `subheader` had the old value again.
- read: the right to publish [WorkspacePublishGate.php:37 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Authorization/WorkspacePublishGate.php#L37), [:37 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Authorization/WorkspacePublishGate.php#L37); the publish stage
  [DataHandlerHook.php:386 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L386), [:320 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L320).
- measured, as a non-administrator: a member with access to live staged and
  published. A member without it staged, and core answered "User could not publish
  records from workspace #1".
- read: the module and `workspace:autopublish` publish every version:
  [WorkspaceService.php:143 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Service/WorkspaceService.php#L143), [:186 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Service/WorkspaceService.php#L186), [AutoPublishCommand.php:80 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Command/AutoPublishCommand.php#L80), [:80 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Command/AutoPublishCommand.php#L80).
- read: core completes the command map with dependent records in
  `processCmdmap_beforeStart`: [DataHandlerHook.php:86 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L86), [:80 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L80).
- measured: a `processCmdmap_beforeStart` hook of an extension loaded after
  EXT:workspaces took one of two publications out of that command map, run as an
  administrator. The other record went live, this one did not. Without the hook it
  did.
- read: [TYPO3-CORE-SA-2026-038](https://typo3.org/security/advisory/typo3-core-sa-2026-038),
  members could skip review stages; fixed in 13.4.42 and 14.3.14.

## Hooks while staging

- measured: `processDatamap_beforeStart`, `processDatamap_postProcessFieldArray`,
  `processDatamap_afterDatabaseOperations`, `processDatamap_afterAllOperations`,
  `processCmdmap_beforeStart` and `processCmdmap_afterFinish` ran before any
  approval.
- read: autotranslate acts on every changed record [DataHandler.php:111 at v3.8.0](https://github.com/thieleundklose/tk-typo3-autotranslate/blob/1568e7802560d9754b246e3093d57f5bdfc5e5f5/Classes/Hooks/DataHandler.php#L111) and translates in
  the same request [DataHandler.php:237 at v3.8.0](https://github.com/thieleundklose/tk-typo3-autotranslate/blob/1568e7802560d9754b246e3093d57f5bdfc5e5f5/Classes/Hooks/DataHandler.php#L237). The hook class does not mention a workspace.
- read: core's webhook for page changes sends the whole row, without asking for the
  workspace: [PageModificationListener.php:47 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/webhooks/Classes/Listener/PageModificationListener.php#L47), [:47 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/webhooks/Classes/Listener/PageModificationListener.php#L47).
- measured: called with the values of a staged page title, that listener sent
  nothing, because `SiteFinder` found no site for the version's uid. Called for a
  live write, it sent one message. The workspace aspect of the process was live.
- read: a stage change sends mail where the workspace asks for it:
  [DataHandlerHook.php:269 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L269), [:254 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L254). Staging changes no stage.

## Who sees a stored version

- read: a backend user's own workspace decides what the frontend shows:
  [BackendUserAuthenticator.php:106 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/Middleware/BackendUserAuthenticator.php#L106), [:106 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/frontend/Classes/Middleware/BackendUserAuthenticator.php#L106).
- measured, two proposals on one page: a visitor and a user working in live see the
  old headings; a user in the proposal workspace sees both new ones, and so does a
  request with a core preview link and no login. The response has no
  `Content-Security-Policy` header.
- read: the preview link names a workspace only [WorkspacePreview.php:204 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Middleware/WorkspacePreview.php#L204), [:204 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Middleware/WorkspacePreview.php#L204), reads every page
  [PreviewUserAuthentication.php:92 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Authentication/PreviewUserAuthentication.php#L92), [:92 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Authentication/PreviewUserAuthentication.php#L92), and lives 48 hours by default:
  [WorkspaceService.php:109 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Service/WorkspaceService.php#L109),
  [PreviewUriBuilder.php:376 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Preview/PreviewUriBuilder.php#L376).
- read: whoever may open the Workspaces module can create that link; the call has no
  further check: [ActionHandler.php:68 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Controller/Remote/ActionHandler.php#L68),
  [WorkspacesAjaxController.php:302 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Controller/WorkspacesAjaxController.php#L302).
- read: the module leaves out records the member may not see:
  [WorkspaceService.php:259 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Service/WorkspaceService.php#L259), [:305 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Service/WorkspaceService.php#L305).
- read: the chat gives no link when the viewer works in another workspace than the
  record's: [ChangePresenter.php:159](https://github.com/lufox-digital/t3x-nr-mcp-agent/blob/2f8d9777bf22aea64f4733223c8232d5fff68aba/Classes/Service/ChangeList/ChangePresenter.php#L159), asked by [ChatApiController.php:2192](https://github.com/lufox-digital/t3x-nr-mcp-agent/blob/2f8d9777bf22aea64f4733223c8232d5fff68aba/Classes/Controller/ChatApiController.php#L2192).
- measured: a frontend function that reads `tt_content` with the query builder's
  default restrictions printed the old and the proposed heading to a visitor. Those
  restrictions do not include the workspace:
  [DefaultRestrictionContainer.php:30 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Database/Query/Restriction/DefaultRestrictionContainer.php#L30), [:30 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/Database/Query/Restriction/DefaultRestrictionContainer.php#L30).
- measured, 13.4.42 only: with the fragment cache on the database backend, a
  workspace preview stored a `stdWrap.cache` entry, and the next visitor got the
  proposed heading. 14.3.12 and 14.3.14 stored none. read: 14.3 asks whether caching
  is allowed, 13.4.42 does not: [ContentObjectRenderer.php:2401 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L2401), [:2370 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L2370).

## What stays after a discard

- measured: the version was gone, core reported no error, and `tt_content` was as
  before. Three `sys_history` rows and three `sys_log` rows stayed; one history row
  held the proposed text.

## Rendering without storing

The prototype was a frontend middleware that needs a backend user, switches the
frontend cache off and sets the overlay, and listeners that put the values onto the
one record.

- read: every language-aware row passes an event whose record can be replaced:
  [PageRepository.php:366 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Domain/Repository/PageRepository.php#L366), [:345 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/Domain/Repository/PageRepository.php#L345), after the overlay
  [PageRepository.php:429 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Domain/Repository/PageRepository.php#L429), [:408 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/Domain/Repository/PageRepository.php#L408). `getRecords()` and Extbase go through it:
  [ContentObjectRenderer.php:4777 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L4777), [:4576 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L4576), [Typo3DbBackend.php:586 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/extbase/Classes/Persistence/Generic/Storage/Typo3DbBackend.php#L586), [:627 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/extbase/Classes/Persistence/Generic/Storage/Typo3DbBackend.php#L627).
- read: the other events: content object
  [ContentObjectRenderer.php:469 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L469), [:513 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/frontend/Classes/ContentObject/ContentObjectRenderer.php#L513), page
  [PageInformationFactory.php:116 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/Page/PageInformationFactory.php#L116), [:132 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/frontend/Classes/Page/PageInformationFactory.php#L132).
- measured, heading: the preview showed the new heading in the content, in a
  `database-query` with `record-transformation` and in a cached fragment. The same
  address without a login showed the old one.
- measured, page: title tag, description and menu were the same in the preview and
  live after `update_page_metadata`.
- measured: `tt_content`, `pages`, `sys_history`, `sys_log`, `sys_preview` and
  `sys_refindex` had the same rows before and after a preview.
- measured, page and fragment caches on the database backend: a visitor's page was
  the same before and after a preview, also when the preview came first. Without a
  listener on `BeforeStdWrapContentStoredInCacheEvent` 13.4.42 would store the
  fragment (read, as above).
- measured, five headings and seven body texts, script, event attributes, line
  breaks and entities included: the value from `DataHandler::checkValue()`
  ([DataHandler.php:1259 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L1259), [:1270 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Classes/DataHandling/DataHandler.php#L1270)) equalled the stored value all twelve
  times, and the preview equalled the live page. The value as the model sent it
  differed from the stored one four times. Fragments cached without a tag and two
  functions with their own query were left out of the comparison.
- measured: a function with its own query showed the old heading in the preview.
- measured: a hook replaced the heading during the write. The tool answered "The
  update did not take" while the replaced value was stored. Inside
  `AssignmentScopeTransaction` ([AssignmentScopeTransaction.php:123](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Scope/AssignmentScopeTransaction.php#L123), [AssignmentScopeTransaction.php:254](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Scope/AssignmentScopeTransaction.php#L254))
  the rollback brought all six tables back.
- read: the values and the reader's rights come from
  [UpdateContentElementTool.php:312](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/UpdateContentElementTool.php#L312) and
  [UpdatePageMetadataTool.php:487](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/UpdatePageMetadataTool.php#L487); the read question of the card
  [UpdatePageMetadataTool.php:454](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Builtin/UpdatePageMetadataTool.php#L454).

## Script in the browser

- measured: a heading with a script, printed raw by TypoScript, was in the page as a
  script. Core's own templates escaped it, and the rich text rules removed the tag
  from a body text.
- measured with Chromium 146 and a small server that sets a cookie named like the
  backend's (`HttpOnly`, `SameSite=Strict`):

  | Header of the page | Script | Request to the backend path |
  |---|---|---|
  | none | ran | with the cookie, answer readable |
  | `sandbox` | did not run | none |
  | `sandbox allow-scripts` | ran | without the cookie, answer blocked |
  | `sandbox allow-scripts allow-same-origin` | ran | with the cookie, answer readable |

- read: the backend cookie is `strict` by default
  [DefaultConfiguration.php:1493 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Configuration/DefaultConfiguration.php#L1493), [:1732 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Configuration/DefaultConfiguration.php#L1732), and the frontend's own content security policy is
  off by default [DefaultConfiguration.php:92 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Configuration/DefaultConfiguration.php#L92), [:111 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Configuration/DefaultConfiguration.php#L111).
