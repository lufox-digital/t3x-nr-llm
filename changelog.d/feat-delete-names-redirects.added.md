- The approval card of `delete_record` names the redirects that lose their
  target with the page: how many, and which addresses (ADR-340). A user who is
  no administrator sees only the redirects for every host and for the hosts of
  their own sites, and only with the right to read `sys_redirect`. When these
  redirects change while the approval waits, the card is shown again. A delete
  that waits for its approval during the upgrade is shown once more, too.
