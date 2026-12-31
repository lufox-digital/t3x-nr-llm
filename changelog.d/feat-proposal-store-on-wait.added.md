- **A waiting run can keep its proposal in a workspace (ADR-327).** An
  `AgentRunRequest` with `storesProposal` has the proposed change of
  `update_content_element` or `update_page_metadata` stored as versions while the run
  waits for its approval, in the workspace that `tools.proposalWorkspace` names. A refusal and every end of the run discard the versions.
