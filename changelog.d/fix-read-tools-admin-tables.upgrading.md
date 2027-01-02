- **Check the tasks that read a table (ADR-341).** This query lists them:
  `SELECT uid, name, input_source FROM tx_nrllm_task WHERE input_type = 'table' AND deleted = 0;`
  A task gets no rows when its `input_source` names `be_users`, `be_groups`, `be_sessions`,
  `fe_users`, `fe_groups`, `fe_sessions`, `sys_file_storage`, `sys_http_report` or a table
  that starts with `tx_nrllm` or `tx_nrvault`. The run form of such a task shows
  "Error reading table" in place of the rows. Open the task in the Tasks module and name
  another table, or change its input type. `sys_log` can be read.
- **Check the runs that read tables only administrators manage (ADR-341).** When a run needs
  one, for example `sys_template`, name the table in the extension setting
  `tools.readRecords.allowedTables`.
