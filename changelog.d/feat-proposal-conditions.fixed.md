- **The privacy purge deletes the texts of a run at the deadline in every case (ADR-327).**
  When the stored proposal of a run cannot be discarded, `nrllm:privacy:purge` deletes the
  run and keeps only a note without a text, which names the versions.
- **A stored proposal is never lost and never takes a person's edit along (ADR-327).** The
  purge and the clean-up lock what they compare and remove. Versions that cannot be
  compared, for example after a change of the encryption key, stay together with their
  note. An update that adds a column to a table does not stop a waiting proposal.
