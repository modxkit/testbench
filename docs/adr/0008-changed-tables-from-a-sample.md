# ADR-0008. Bringing back only the changed tables

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

The snapshot of [ADR-0003](0003-transactions-with-snapshot-fallback.md) rebuilds every table after every test. An extra with tables of its own cannot use the default transaction, so it pays that price in every class. In the suite that led to this record — 3137 tests of an extra with 18 tables of its own — two thirds of the run went into it.

Most tests write to a handful of tables. Knowing which ones would be enough, but a wrong guess is worse than a slow run: the dirt surfaces in another test.

## Options considered

1. **Compare the schema and the rows before and after.** Prototyped earlier and rejected: the comparison of the schema failed silently — `group_concat_max_len` truncated the schema, and none of the four kinds of change was noticed.
2. **Log the writes of the core connection.** Misses other connections and subprocesses.
3. **Triggers on every table.** They change the database under test and do not see `TRUNCATE`.
4. **Ask the server.** `performance_schema` counts row writes per table whoever makes them; the data dictionary and InnoDB tell of `ALTER`, `TRUNCATE` and recreation. Chosen.

And how to offer it: replacing the behaviour of `RefreshesDatabase` would have changed the isolation of every consumer in a minor release, so it is a trait of its own.

## Decision

- `Concerns\RefreshesChangedTables` switches the strategy to `Isolation\SampleIsolation`. The defaults stay.
- The clean database is the baseline plus the tables of the package. Its rows are copied to `<name>_base`; for every table five marks are kept: the write count, the time those writes took, the creation time, the InnoDB file number and `AUTO_INCREMENT`. No single one of them sees everything: `TRUNCATE` changes only the file number, renaming resets the count.
- The restore checks itself: the marks are read once more, and the server must have counted exactly as many writes as the restore made.
- Any doubt is resolved by the full restore, never by a guess. A server that cannot be relied on is a reason to be named, not an error.
- The marks are compared before a test as well as after it: hooks of a class, a package definition and dead child processes write between the tests.
- A run cut short leaves a file in the environment directory. The number of tables, the only sign until now, says nothing for a package without tables or for rows written outside of a test.

## Consequences

**Positive.** The full run of that suite went from 42 min 17 s to 14 min 12 s with the same tests and assertions (measured with the implementation this one was taken from). The trait is replaced in one line.

**Negative.** A third strategy to choose from. Rows a class prepares in `setUpBeforeClass()` are undone before its first test. A second database on the server and the privileges for it. MariaDB gains nothing. Changing the structure of a table still costs a full restore, about two seconds.
