# UPGRADE FROM 5.x to 6.0

This document is not a change log. It is a checklist of steps to perform when upgrading from 5.x to 6.0.

## Upgrade checklist

1. Back up the PostgreSQL databases (databox, expose, uploader).
2. Apply the changes listed in the sections below.
3. Run `bin/migrate.sh`.

## Databox

- **Values of the entity lists (`POST /attribute-entities`)**: a value is no longer duplicated.
  When the list already has one with the same `value`, the same `parent` and the same `note`, the
  call answers that existing value (201) and ignores the other fields sent; when that value was
  rejected from the list, the call is refused (422). A client creating homonyms on purpose must
  give them distinct `note`s.
