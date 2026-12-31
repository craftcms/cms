# Import

Bringing outside data into Craft as elements, by running an import plan against a source file.

## Language

**Import plan**:
A saved, ordered set of steps that turns a source file's data into elements.
_Avoid_: Import, import job

**Step**:
One part of an import plan that maps a source's data onto one kind of element.
_Avoid_: Importer, mapping

**Run**:
One execution of a whole import plan, started by a person from the control panel or by the command line.
_Avoid_: Import, job, batch

**Step run**:
One step's share of a run.
_Avoid_: Sub-run, job

**Item**:
One record of a step's source data, such as a CSV row or a JSON object.
_Avoid_: Row, record, entry

**Outcome**:
What happened to an item in a run: created, updated, unchanged, skipped or failed.
_Avoid_: Result, status

**Run status**:
Where a run stands: pending, running, successful (finished with no failed items), failed (finished with at least one failed item) or stopped (didn't finish).
_Avoid_: Completed, completed with errors, partial

**Failure**:
The record a run keeps of an item that failed: the item's own data and why it couldn't be imported.
_Avoid_: Error, problem

# Activity

The record of what happened across the system, who did it, and what it happened to.

## Language

**Operation**:
A larger process that an activity event happened as part of, such as an import run.
_Avoid_: Run, batch, root event

**Origin**:
The automated process that caused an event, such as Import, shown alongside the actor.
_Avoid_: Source, via
