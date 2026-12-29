- **A backend group needs an exclude-field grant for the governance fields of a
  configuration.** `tables_modify` on `tx_nrllm_configuration` no longer conveys
  the daily limits, the allowed groups, tool groups and guardrails, the excluded
  tools, the data class of the system prompt, the second approver, the draft
  workspace and the assignment scope. The same holds for the data class of
  `tx_nrllm_promptsnippet`. Administrators are not affected. Tick the fields
  under "Allowed fields" in the groups that must change them (ADR-169,
  section 4).
- **A copy that would lose a value is refused.** This holds for a configuration,
  a prompt snippet and a task with a value in a field that the user may not set,
  for example a daily limit, the rule judge or the privacy level of a task.
  TYPO3 gives a new record the default of such a field, so the copy was less
  restricted than its source.
