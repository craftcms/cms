# Import runs live in their own table; activity groups them with operationId

A run has state that changes while it runs, keeps its own retention (the last 25 per plan), and holds up to 100 failures per step run. Activity is an append-only log, purged by a site-wide duration, so runs get an `importruns` table, and activity only records that someone ran a plan plus the element changes the run made.

Those element changes are grouped by a new nullable, indexed `operationId` column rather than `rootEventId`. `rootEventId` means "a revision of": timelines hide events that have one, and they're deleted with their root. Using it for runs would hide every imported change from its element's timeline, and would erase that history when the run is pruned.

## Considered Options

- Activity-only runs ("Run started"/"Run finished" events): no place for live state or per-plan retention.
- A generic "job runs" feature shared with resaves and indexing: nothing else needs it yet; `importruns` can be generalised later.
- Storing each changed element's ID on the run: duplicates activity, and grows with the size of the source file.
