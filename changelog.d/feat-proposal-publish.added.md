- **An approval publishes the stored proposal (ADR-327).** Where a run keeps its
  proposal in a workspace, the approval makes exactly those versions live and does not
  run the tool again. When the live record or a version changed since, the card is shown
  again. When an extension changes the record while it goes live, everything is taken
  back.
