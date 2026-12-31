- **You can see a proposed change on its page before you approve it (ADR-327).** Name a
  workspace in the new setting `tools.proposalWorkspace`, which is 0 (off) by default. A
  change to the fields of a page or a content element that the assistant proposes in the
  chat then waits in this workspace, the approval card links to the page with it, and the
  approval publishes exactly this version. The module AI > Operation > Tools says whether
  the workspace works and what is missing. The page "Set up the preview" of the manual
  leads through the steps. **Other extensions that react to a saved record, for example an
  automatic translation, get the text already when it is stored, before the approval, and
  can send it to an external service.**
