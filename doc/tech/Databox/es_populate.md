---
title: 'Elasticsearch populate'
---

# Elasticsearch populate

A populate (`fos:elastica:populate`, or "Add Populate" in the admin, which queues an
`ESPopulate` message run in a child process by `ESPopulateHandler`) rebuilds an index from
the database. FOS Elastica creates a new physical index (`<prefix><index>_<env>_<date>`),
copies the entities into it page by page, then switches the alias (`<prefix><index>_<env>`)
to it and deletes the old one. On a large instance, this takes hours.

To measure a populate on a large database without a production copy, generate one with
[`app:perf-dataset:generate`](./perf-dataset.md).

## Order of the documents

Every index is filled from the most recent items to the oldest (`created_at DESC, id ASC`, the
`getESQueryBuilder()` of each repository, paginated by `AbstractPagerProvider`), except `face`
(the attributes with an embedding, by `id`). Each page is served by a composite index on
`(created_at DESC, id ASC)`: `asset_created_at_id_idx`, `collection_created_at_id_idx`,
`basket_created_at_id_idx`, `message_created_at_id_idx` and `attribute_entity_created_at_id_idx`
(the asset data templates and workspace templates are too few to need one). The pages of `face`
are paginated by `FacePagerProvider` and served by the partial index `attribute_embedding_id_idx`
(`attribute (id) WHERE embedding IS NOT NULL`), which holds the faces only. The pages are still
read with `LIMIT` / `OFFSET`: a page far in a large table costs more than the first ones.

## Switch first

With `--switch-first` (or the **Switch the alias first** box of "Add Populate"), the populate
creates the new physical index, switches the alias to it right away (the old index is deleted,
or closed with `--no-delete`), then fills it. It is meant for an old index that cannot be used
any more (outdated mapping, broken index): the searches see an index with the right mapping
that fills up, the most recent items first, instead of the wrong one for hours.

- The searches are incomplete until the end of the populate.
- The writes made during the populate reach the new index through the alias, and are still
  journaled and replayed at the end (see below): a page read from the database before a write
  and sent after it would bring the former state of its documents back.
- The mapping of the new index is checked before the switch, the existence of the index before
  every page; there is no second switch at the end.
- A failure after the switch (page in error, memory exceeded, lost lock, pass deleted from the
  admin) ends the pass in error and leaves the partial index behind the alias: populate again.
  There is no way back to the old index.
- `--switch-first` is refused with `--no-reset`. On an index without alias (the test
  environment), the index is recreated in place before being filled, as without the option.

The pass records the mode in its stats (`switchedFirst`).

## Writes made during a populate

Meanwhile, the searches and the live writes go through the alias, to the old index: an
ACE granted or revoked, an asset deleted or moved to the trash, a document reindexed… A
document already copied to the new index (or read from the database before the change and
copied after it) would come back with its former rights after the switch.

While the populate lock of an index is held, every live write to it is therefore journaled
in Redis, before being sent (`PopulateWriteJournal`):

- the ids of the documents indexed or deleted one by one (`IndexPersister`, through
  `Alchemy\ESBundle\Indexer\IndexWriteJournalInterface`): set `es_populate_dirty_<prefix><index>_<env>`;
- the `update_by_query` / `delete_by_query` requests (`ElasticSearchClient`, `IndexCleaner`):
  list `es_populate_dirty_queries_<prefix><index>_<env>`, in their order.

Right after the switch of the alias, the populate moves the journal aside, releases its lock
and replays it on the new index (`PopulateWriteReplayer`): the queries first (scripts that set
a value), then the documents, reindexed from the database through the usual `ESIndex`
message, which have the last word. The counts are recorded in the stats of the pass
(`replayedQueries`, `replayedDocuments`).

Guarantee: a write made before the switch is either in the database the populate copies, or
replayed; a write made after the switch reaches the new index through the alias (the journal
is written before the request, so a write it misses can only be sent after the switch). The
only window left is between the switch and the end of the replay, where a replayed query may
land after a newer write to the same documents; the documents reindexed from the database
do not have this issue.

## Lock, owner and heartbeat

Two populates of the same index never run at once: `PopulatePassListener` takes a Redis lock
per index (`es_populate_<prefix><index>_<env>`, see `PopulateLockManager`). Next to it, the owner of
the lock is recorded (`es_populate_owner_<prefix><index>_<env>`: run id, pass id, host, pid) with a
heartbeat, renewed at every step of a page and every 30 s while its documents are transformed.
The lock lives 30 minutes after the last heartbeat, so a killed worker frees the index by itself.

- Releasing a lock by hand (`app:es:populate-unlock`, or "Release lock" in the "Add Populate"
  admin page) is refused while the heartbeat of its owner is less than 5 minutes old, unless
  forced (`--even-if-alive`, "even if alive" box).
- A populate that loses its lock stops at its next heartbeat and deletes the index it was
  building.
- When the child process of `ESPopulateHandler` dies, only the passes of its own run are
  closed (`closeDeadPasses`, by run id), and a lock is only removed if this run owns it: a
  populate of one index started from the admin meanwhile keeps running.

## No index created by a write

Elasticsearch creates a missing index on the first document written to it, with a dynamic
mapping (`users` / `groups` in `text`: the ACL filters stop matching). Hence:

- the orphan indices a populate removes before starting never include an index still being
  built by a live populate (`es_populate_building_<physical index>`, renewed by its heartbeat);
- a failed or canceled populate only deletes its own index, never the one another populate is
  building;
- before every page, the populate checks that its index still exists, and stops otherwise;
- before the switch of the alias, it checks that the index carries the mapping it created (the
  `_meta.model` of FOS Elastica, and the configured type of every field): otherwise the alias
  is not switched, the pass ends in error and the index is deleted.
