- **A run on SQLite with PHP 8.2 or 8.3 goes on after the database has ended a
  transaction of a tool call.** SQLite does that when the disk is full, and a hook
  of the installation can do it. The next transaction of the same process was
  refused, so the run failed or a write was refused. MySQL and MariaDB were not
  affected.
