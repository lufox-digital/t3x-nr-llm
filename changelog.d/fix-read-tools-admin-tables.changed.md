- **The read tools leave out tables that only administrators manage (ADR-341).**
  The behavior changes for every user: tables with `ctrl.adminOnly` in their TCA, such as
  `sys_template`, and tables an extension closes with `ctrl.EXT.nr_llm.closedForTools`
  are left out. The new setting `tools.readRecords.allowedTables` names single tables the
  tools may read. It is empty by default. Columns of the TCA type `password` are left out
  in every table.
