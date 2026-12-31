- **Groundwork for a preview of a proposed change (ADR-327).** A new column
  `proposal` on `tx_nrllm_agentrun` can note the workspace versions of a waiting
  proposal; run the database update. Nothing stores a proposal yet.
  `nrllm:agent:reap` and `nrllm:privacy:purge` already discard noted versions, and
  the purge keeps a run whose versions it cannot discard.
