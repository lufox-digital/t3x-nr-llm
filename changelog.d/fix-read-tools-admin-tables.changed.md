- **BREAKING: the read tools leave out tables that only administrators manage (ADR-341).**
  For every user, tables with `ctrl.adminOnly` in their TCA, such as `sys_template`, and
  tables an extension closes with `ctrl.EXT.nr_llm.closedForTools` are left out. An
  installation whose runs read such a table names it in the new setting
  `tools.readRecords.allowedTables`, which is empty by default. A process run about a
  record of such a table is refused too. Columns of the TCA type `password`, and the
  column where TYPO3 keeps the original values for a translation, are left out in every
  table.
- **BREAKING: the table input of a task leaves out the fixed list of the read tools (ADR-341).**
  The record picker and the run refuse accounts, sessions, file storages and the tables of
  nr_llm and nr_vault, and they leave out the same columns. A task that names one of these
  tables needs another input. A table is read only under the name that the database lists.
  `sys_log` and `adminOnly` tables can still be read.
