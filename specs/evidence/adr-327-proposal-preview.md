<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# Evidence for ADR-327: a proposal is seen before it is approved

ADR-327 names no line numbers, because a record outlives them. This file holds
them, each pinned to a commit or tag, so they do not move. Read and measured on
2026-12-31.

- **read**: the code says so at the named place. Nothing was run.
- **measured**: a throw-away functional test ran it on TYPO3 13.4.42, 14.3.12 and
  14.3.14, PHP 8.5, SQLite, with EXT:workspaces, EXT:fluid_styled_content and
  EXT:seo. The three versions agree unless a line says otherwise.
- **measured again**: the same tests and ten more ran a second time on 13.4.42 and
  14.3.14, PHP 8.6, SQLite through a stand-in database driver, now with the caches `rootline`, `pages` and `hash` on
  the database backend. The testing framework switches `rootline` off by default,
  which hid the leak of the way that stores nothing in the first run.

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

- read: settling, cancelling and dead-lettering a run are four methods of the run
  persister. They share one method that every change of state uses, [AgentRunPersister.php:1624](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunPersister.php#L1624); one caller, the completion store, does the
  transition itself, [AgentRunPersister.php:1580](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/AgentRunPersister.php#L1580).
- read: a tool is executed at one place, [ToolLoopService.php:3425](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L3425), inside a transaction only when
  the run has an assignment scope, [ToolLoopService.php:3400](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/ToolLoopService.php#L3400).
- read: background runs carry an origin. A chat run does not, but neither does a run
  of the tool playground or of an editor action:
  [AgentRunRequest.php:86](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Agent/AgentRunRequest.php#L86).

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

## The versions of one call

A changed heading or page title, stored and published or discarded by a member who is
no administrator, on 13.4.42 and 14.3.14. Every versioned table was read before and
after.

| Record | Versions core made | Kept in the proposal | Left after publishing or discarding |
|---|---|---|---|
| Element with an image | element, its reference | both | none |
| Element with a translation | element, translation | element | none |
| Element with an image, translation with an image of its own | two elements, two references | element, its reference | none |
| Page with an image, translation with the same or its own image | two pages, two references | page, its reference | none |
| Element whose translation takes the changed column over | element, translation with the new value | nothing is stored | none |
| Page with an image, translation without one | two pages, a reference, a **new** reference | nothing is stored | none |

- measured: publishing or discarding the record's version takes its references along. It
  leaves the versions of the translations; discarding such a version takes its own
  references along.
- measured: the versions of the translations held the live value in the changed column,
  except where the column is set up to follow the original. Publishing only the
  original then left the translation on the old value.
- measured: in the last row of the table, dropping the translation's version left a new
  reference that core attached to the original page when it was published. The same
  call in live attaches it to the translated page.
- measured: storing changed `tstamp` of the live references of the record and of its
  translations, on 13.4.42 also `pid` of a reference of a translated page. A discard
  does not undo this.
- measured: without the right to change `sys_file_reference` the publication changed the
  live heading and left the version of the reference.
- measured: in a workspace with a stage of its own, a member could store and discard,
  and core refused to move the version to the publish stage. An owner could.
- measured: a member without any right on the page sees the proposal through an address
  that only calls `setTemporaryWorkspace()`.
- measured: a user who is no member any more cannot discard and gets no error; core's
  command line administrator can. read: core's own publishing command uses that user:
  [AutoPublishCommand.php:62 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/workspaces/Classes/Command/AutoPublishCommand.php#L62).

## Publishing

- read: `version_swap()` [DataHandlerHook.php:336 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L336), [:270 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L270); the kept fields
  [DataHandlerHook.php:412 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L412), [:346 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L346); the write over the live row [DataHandlerHook.php:473 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L473), [:407 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L407).
- measured: published alone while another version waited, the live row equals the
  version except for `uid`, `crdate`, `t3ver_oid` and `t3ver_wsid`; the other
  version stayed.
- measured: `header` staged, then `subheader` edited live, then published: the live
  `subheader` had the old value again.
- measured: a version holds empty columns in the form the field type asks for, so
  publishing also turned `NULL` into an empty string and an `fe_group` of `0` into an
  empty one, in columns nobody proposed.
- measured: storing numbered the order of the live file references anew (256 became
  1), and publishing brought the old number back.
- measured: publishing moves the history entries of the version to the live record.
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

- read: the option "publish only from the publish stage" refuses a version in another
  stage: [DataHandlerHook.php:387 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L387),
  [:656 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L656). Who may move a version there:
  [DataHandlerHook.php:282 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L282), [:395 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L395).
- measured again, with that option (`publish_access` = 1) and a new version: the
  command map of the module and `workspace:autopublish`, run as an administrator,
  left the live heading as it was. A member with access to live got "Records in
  workspace #1 can only be published when in "Publish" stage", then moved the version
  to stage -10 and published it, without an error.
- measured again: the same member did both steps inside `AssignmentScopeTransaction`.
  After the rollback the six tables were as before. The member then discarded the
  version, and it was gone.
- measured again: a hook changed `subheader` during the publication of a new
  `header`. The whole live row differed from the version, the rollback brought the
  live row back, and the version was still there. Without the hook the row equalled
  the version. Left out of the comparison: `uid`, `crdate`, `tstamp`, `sorting` and
  the version columns.
- read, not measured: on MySQL and MariaDB a statement that commits implicitly ends
  the transaction, and the rollback then fails instead of reporting success:
  [AssignmentScopeTransaction.php:254](https://github.com/lufox-digital/t3x-nr-llm/blob/962bc1fe05cccfc317a33c35526d10993b42bcf1/Classes/Service/Tool/Scope/AssignmentScopeTransaction.php#L254).
- measured again: a visitor who opened the page changed `SYS_LASTCHANGED` of the live
  row and no other column. The version did not change, and the preview changed
  neither. read: [RequestHandler.php:990 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/frontend/Classes/Http/RequestHandler.php#L990),
  [TypoScriptFrontendController.php:408 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/frontend/Classes/Controller/TypoScriptFrontendController.php#L408).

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
- read: a stage change and a publication send mail to the recipients that the command
  names, and to nobody without one (`StageChangeNotification::notifyStageChange()`, the same
  at 13.4.42 and 14.3.14):
  [DataHandlerHook.php:269 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L269), [:254 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/workspaces/Classes/Hook/DataHandlerHook.php#L254). Staging changes no stage.
- measured, both versions: with all notification settings of the workspace on and default
  recipients set, no step of a proposal sent a mail. When a command named a recipient, or
  core was changed to use the default recipients, the same test failed.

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

## A stored version and the caches

A page title was stored in the proposal workspace. The page below it, whose
breadcrumb reads the root line, was opened as a preview in three ways: by a
middleware that calls `setTemporaryWorkspace()` for one request, by a user who works
in the workspace, and by a core preview link. Each ran with empty caches and with
caches a visitor had filled.

- measured again, all six cases: the preview showed the new title in breadcrumb and
  menu. Only `rootline` held the text, under `1__0_1_0_0` and `2__0_1_0_0`. A visitor
  reads `1__0_0_0_0` and `2__0_0_0_0` and saw the old title.
- positive control: after a visitor's request the same search found the live title
  under `2__0_0_0_0`.
- read: the part of the key that is 1 for the preview is the workspace:
  [RootlineUtility.php:141 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L141), [:143 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L143).
- measured again, 13.4.42: `stdWrap.cache` kept the preview's fragment under the
  visitor's key, and the visitor got it. With a listener on
  `BeforeStdWrapContentStoredInCacheEvent` that adds the workspace to the key, the
  visitor got the old fragment. 14.3.14 stored nothing.
- measured again: with a workspace root line already cached, the preview after storing
  showed the new title in the menu and the old one in the breadcrumb. After a discard
  the breadcrumb still showed the discarded title. Flushing the tags `pageId_<live>`
  and `pageId_<version>` of the cache group `pages` corrected both, and no entry held
  the text any more.
- measured again: a backend user who is no member got the live page at the
  middleware's address, a member got the proposal. Without a login it was the live
  page. read: [BackendUserAuthentication.php:1703 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Authentication/BackendUserAuthentication.php#L1703),
  [:1790 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/core/Classes/Authentication/BackendUserAuthentication.php#L1790).

## The finished preview

- measured, 13.4.42 and 14.3.14, Chromium: the answer of the finished preview of a
  heading with a script, an image that fails with a handler, a form, an image and a frame
  of the backend and an image on a second host, in a template that prints the heading raw.
  The browser held a backend session cookie with `SameSite=Strict`.
  - With the headers as sent: no script and no handler ran, the form was blocked, the
    second host saw no request, and no request to the backend carried the cookie.
  - The same answer without `Content-Security-Policy`: the script and the handler ran, the
    form was sent, all requests to the backend carried the cookie, and the second host was
    asked for its image with the address of the site as referrer.
- measured, 13.4.42 and 14.3.14, real requests to PHP's own web server: a plugin that
  prints and ends the request with `exit`, one that throws an
  `ImmediateResponseException`, and one that breaks with an `Error` all answered with both
  headers, for the preview address; `exit` also for a member at work. Without the headers
  that are sent ahead, `exit` and `Error` answered without them. With the policy of the site
  switched on, the answer had both policies, once each. A visitor's answer had neither
  header of ours. A plugin that sent a `Cache-Control` of its own before `exit` kept that
  one, and the sandbox stayed.
- read: core's page resolving returns the answer for a page with restricted access and
  throws no `PropagateResponseException`, on both versions. measured: the error page of the
  site had both headers. A visitor got 403, an approver outside of the group 404.
- measured, 13.4.42 and 14.3.14, Chromium: a web font from the site's own host was not
  used in the preview. The page has the origin `null`, so the browser asks for
  `Access-Control-Allow-Origin`, and the text appeared in a standard font. Without the
  policy, and with that header on the font file, the web font was used.
- measured, both versions: for the preview address, a member who works in the workspace
  and a core preview link, each with empty and with filled caches, a visitor got the same
  answer before and after. Without the listener for `stdWrap.cache` the test failed on
  13.4.42.
- measured, both versions: core switches the page cache off for a workspace. Switching it
  off once more in the middleware changed no result, so the code does not do it.

## What stays after a discard

- measured: the version was gone, core reported no error, and `tt_content` was as
  before. Three `sys_history` rows and three `sys_log` rows stayed; one history row
  held the proposed text.

## Rendering without storing

The prototype was a frontend middleware that needs a backend user, switches the
frontend cache off and sets the overlay, and listeners that put the values onto the
one record. This way is rejected, for the first result below.

- measured again, both versions, empty caches: a preview of the page below the one
  whose title was proposed stored the proposed title in `rootline` under
  `2__0_0_0_0`. The next visitor, without a login, saw it in the breadcrumb. The menu
  and the title tag were not affected. read: the root line sends each page through
  the overlay event, [RootlineUtility.php:1394 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L1394), [:1387 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L1387), and
  stores the result, [RootlineUtility.php:455 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L455), [:448 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/core/Classes/Utility/RootlineUtility.php#L448). The entry
  lives 30 days by default, [DefaultConfiguration.php:227 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Configuration/DefaultConfiguration.php#L227), [:246 at 14.3.14](https://github.com/TYPO3/typo3/blob/v14.3.14/typo3/sysext/core/Configuration/DefaultConfiguration.php#L246).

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
- measured, page and fragment caches on the database backend, root line cache off: a
  visitor's page was the same before and after a preview, also when the preview came first. Without a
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

- measured with Chromium's headless shell, page and second host on two ports: with
  `sandbox; default-src 'self' 'unsafe-inline' data:` the page's own style sheet,
  image and frame were requested without the cookie, and the image on the other host
  was not requested. Script, font and SVG sprite did not work. Without the header the
  other host was contacted and the cookie was sent.
- measured: core's rich text processing, with the complete preset of
  EXT:rte_ckeditor 13.4.42, and core's frontend sanitizer keep an image whose address
  is on another host.
- read: the backend cookie is `strict` by default
  [DefaultConfiguration.php:1493 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Configuration/DefaultConfiguration.php#L1493), [:1732 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Configuration/DefaultConfiguration.php#L1732), and the frontend's own content security policy is
  off by default [DefaultConfiguration.php:92 at 13.4.42](https://github.com/TYPO3/typo3/blob/v13.4.42/typo3/sysext/core/Configuration/DefaultConfiguration.php#L92), [:111 at 14.3.12](https://github.com/TYPO3/typo3/blob/v14.3.12/typo3/sysext/core/Configuration/DefaultConfiguration.php#L111).

## Publishing: locks and an early end of the transaction

- read: Doctrine DBAL 4.4.5 offers `QueryBuilder::forUpdate()`. It appends `FOR UPDATE` on
  MySQL, MariaDB and PostgreSQL and refuses on SQLite. TYPO3's own query builder has no
  such method in 13.4.42 and 14.3.14; its inner builder is marked internal. The publisher
  appends the clause itself, as three other classes of this extension do.
- measured with MariaDB 10.11.20, MySQL 8.4.13 and PostgreSQL 17.11 on TYPO3 14.3.14: while
  the publication is between its comparison and its first write, a second connection
  cannot change the run, a version or a live row. Without the lock it can, on all three.
- measured on SQLite: the second connection is refused with and without the clause,
  because the transaction has already written its marker row.
- measured: an extension that edits a row while the user is resolved or after the stage
  is set is found, and nothing is published. An edit of a live file reference that an
  extension makes at the start of core's own publication is not found.
- measured, on all four databases: a commit that fails with the changes stored, with the
  changes gone, and with rows that cannot be read; a commit of an extension before, between
  and after the versions. The lost transaction was played with `COMMIT` and `ROLLBACK`.

## The setting, switched on and off

- measured on 13.4.42 and 14.3.14: with a proposal waiting and the setting back at 0,
  a member at work in the workspace and core's preview link got the page without the
  headers of the preview, because the workspace was compared with the setting alone. It
  now counts as long as a run holds a proposal in it.
- measured on both: after switching off, or after naming another workspace, the approval
  publishes the stored version and a refusal discards it. After the workspace was deleted,
  an approval changes nothing, and the versions stay.
- measured in Chromium on 14.3.14, with the chat of nr_mcp_agent and a scripted model, for
  a text element, one with an image and one with a translation, each refused once and
  approved once: the preview shows the change, the page of a visitor stays as it is while
  the proposal waits and after a refusal, and shows the change after the approval. The
  translation stays. No version is left. 20 of 20 comparisons.

## Conditions found for the rejected way, checked against storing

| Condition | Applies to storing | Answer |
|---|---|---|
| No proposed value in the root line cache of visitors | No, the key holds the workspace (measured) | The test with real caches stays; page tags are flushed |
| One call per turn | Yes | Only a turn with exactly one call that needs approval is stored |
| A reader who may not set every field sees less | No, the preview is the stored version | None needed |
| Limit where the page may load from | Yes | `default-src 'self'` beside `sandbox` |
| Digest without `SYS_LASTCHANGED`, compared inside the transaction | Yes, for the live row (measured) | Taken over |
| Read back the whole row | Yes (measured) | Taken over |
| Rollback on MySQL and MariaDB | Yes, can fail there (read) | Reported from what the rows say; named as not stopped |
| Cards that already wait, partial writes, mapped tables | Cards: empty column. Partial writes and mapped tables: yes | Today's path in all three |
| Decision with the ticket's text in view | Decided for storing | None needed |

## Conditions of the second check

| Condition | Answer |
|---|---|
| Several versions of one call | Taken over: a set, see [the versions of one call](#the-versions-of-one-call) |
| Workspace and whole set in the column, one transaction | Taken over |
| Clean-up leaves queued runs and runs with a valid lease alone | Taken over: it looks at ended runs only |
| Purge discards for every run with a filled column | Taken over; of a run it cannot discard for only the note is kept |
| Who discards when the user is gone | The clean-up command, as core's command line administrator |
| Workspace with stages of its own | Refused, except for owners and administrators |
| Only a caller that asks | Taken over: the live chat |
| Runs with an assignment scope | Today's path |
| The preview asks the card's question | Taken over |
| Address and reason in this extension's card view | Taken over into the step of the preview address |
| Larger estimates, a split of the second step | Taken over |
