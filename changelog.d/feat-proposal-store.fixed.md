- **A process on SQLite with PHP 8.2 or 8.3 goes on after the database has ended
  a transaction of a tool call.** SQLite does that when the disk is full, and a
  hook of the installation can do it. The next transaction of the process was
  refused. If that was the one that stores the step of a tool call, the run was
  marked as failed: the change stays, but the run shows no step for it. The
  history of the record and the system log show the change. If a later transaction
  of the same process failed too, what the process wrote after that was lost when
  it ended. MySQL and MariaDB are not affected.
- **A tool call that cannot begin or commit on SQLite reports the cause.** With a
  full disk it reported "no transaction is active" instead, on every version of
  PHP. After a commit that failed, the transaction stayed open and the next call
  was refused; it is taken back now.
