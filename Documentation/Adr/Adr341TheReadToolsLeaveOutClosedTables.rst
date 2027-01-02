.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-341:

=================================================
ADR-341: The read tools leave out closed tables
=================================================

:Status: Accepted
:Date: 2027-01-02
:Amends: :ref:`ADR-042 <adr-042>` (``adminOnly`` and password columns hold for
    every user), :ref:`ADR-047 <adr-047>` (``get_fal_references`` asks the table
    gate for every user), :ref:`ADR-130 <adr-130>` (constraint 5) and
    :ref:`ADR-131 <adr-131>` (the record picker has the fixed list)
:Authors: Lufox Digital GmbH

Context
=======

:ref:`ADR-042 <adr-042>` gave the read tools a fixed list of tables they leave
out and asked TCA ``ctrl.adminOnly`` for non-admins. A fixed list knows the
tables of TYPO3 and of this extension. It cannot know the tables of every other
extension, and an extension had no way to add one.

Decision
========

**A closed table is left out for every user.** A table is closed when its TCA
sets ``ctrl.adminOnly``, or when its extension sets
``ctrl.EXT.nr_llm.closedForTools``. :php:`TableReadAccessService::canReadTable()`
decides it, so every tool that asks this gate follows: the record readers, the
record history, the schema tools and the file references.

**The marker lives in TCA.** An extension sets it without a dependency on
nr-llm, and an installation can set it in ``TCA/Overrides``. An event would
need a listener class and would be asked for each table of a search.
:php:`TableReadAccessService::isSensitiveTable()` reports a marked table too, so
the writing tools that take any table refuse it: ``create_record_draft``,
``attach_file_to_record`` and ``set_file_reference_alternative_text``. A tool made
for one table, such as ``create_redirect`` for ``sys_redirect``, does not ask.

**A setting opens single tables.** ``tools.readRecords.allowedTables`` is empty
by default. It gives no user a right and opens no table of the fixed list. A
configuration that cannot be read opens nothing.

**Some columns stay closed.** A column of the TCA type ``password`` is closed in
every table, whatever its name. So is the column that
``ctrl.transOrigDiffSourceField`` names, because the DataHandler stores there the
values of all fields of the original record. In a table that only the setting opens, hidden
columns (``passthrough`` and the ``hidden`` element), columns without TCA and
``flex`` columns are closed as well. A FlexForm can hold a password field that
its column does not announce.

**Nothing is hidden silently where it misleads.** ``get_fal_references`` tells
an administrator how many references lie in tables it does not read. Without the
number, a file used only there reads as unused.

**The table input of a task uses the fixed list.**
:php:`RecordTableReader` serves the record picker and the table input of a task.
It belongs to the core and must not depend on the tool module
(:ref:`ADR-090 <adr-090>`), so the fixed list and the ``password`` check stand in
:php:`ProtectedTables`, which both sides use. The reader refuses the fixed list and the session tables and leaves out the same
two kinds of columns. It reads a table only under the name that the database
lists, because a database can resolve another spelling to the same table. ``sys_log`` stays open there, because an administrator names it and the
task form offers it as the example. A closed table can be chosen for a task for
the same reason: a person names it, and no model does.

Alternatives
============

- **A longer fixed list.** It would again cover only the tables known today.
- **Opening a table by user right.** An administrator has every right, so a
  right cannot tell one table from another.

Consequences
============

- ● A new ``adminOnly`` table is left out without a change here.
- ● An extension decides about its own tables.
- ◑ The behavior changes: a run that reads ``sys_template`` or another
  ``adminOnly`` table with ``read_records`` needs the setting.
- ◑ A task whose table input names a table of the fixed list, such as
  ``tx_nrllm_task``, reports that the table cannot be read.
- ◑ A process run about a record of a closed table is refused at its start and
  when it continues, because :php:`SubjectRecordAccess` asks the same gate.
- ◑ The schema tools leave closed tables out too, because they share the gate.

**Net Score:** +1
