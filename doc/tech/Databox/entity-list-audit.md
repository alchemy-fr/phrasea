---
title: 'Entity list audit'
---

# Entity list audit

The quality of the AI suggestions and of the search depends on the values of the
[entity lists](./entity-lists.md). The audit of a list tells the people who manage its values
which ones lack examples, are often declined or probably duplicate another one.

## Running an audit

`POST /entity-lists/{id}/audit` (right to manage the values of the list, `EDIT_VALUES`) queues an
[operation task](./operation-tasks.md) `audit_entity_list` and answers `202 {taskId}`; while an
audit of the same user is pending or running on the list (for less than 6 hours), its task is
answered instead of a new one. `GET /entity-lists/{id}/audit-tasks/{taskId}` follows it
(`{status, output, progress, itemTotal}`, only for its requester), and
`GET /entity-lists/{id}/audit` gives the last report of the current user, `204` without one. An
integration key cannot audit (its counts would cover the assets of the integration owner).

The report is stored in `entity_list_audit`: one per list and user, replaced by their next audit,
deleted with the list, and only shown to its requester.

## Rights

A worker has no token: the processor puts in the payload the user, their groups and the
definitions bound to the list they may read (`VIEW_ATTRIBUTES`), resolved when the audit is asked
for. Everything is counted in the asset index with these rights
(`AssetSearch::createBaseFilterQueries()`, quarantined assets included when the user has access to
them), leaving out the values of a definition an asset policy hides from the user on their asset
(`HiddenAttributeScope`). An administrator only sees what their own rights give: the report says
so. Doctrine only loads the image embeddings of the sampled assets, by their IDs.

## Measures

The approved values are audited, but the placeholders and the depths no attribute of the list
accepts (every depth when no attribute uses the list yet). The terms go by batches of 100, two
search requests each (`AttributeValueSearch::countAudit()` and `sampleValidatedAssets()`), the
entity manager cleared in between; the report is only written at the end, so a cancelled audit
leaves the previous one in place.

- **examples**: the validated values (`Attribute::isValidated()`: written by a person, or written by
  an AI and accepted by a person);
- **diversity**: the mean cosine similarity of the image embeddings (of the most represented model)
  of 20 assets holding a validated value, newest first, from 5 examples; 0.95 or more gives a
  diversity of 0, 0.80 or less a diversity of 1, linear in between. Without a similarity
  integration, it is not measured;
- **acceptance**: AI values accepted / (accepted + declined suggestions), from 5 decisions.

Score = `100 × (0.5 × min(1, examples / 20) + 0.25 × diversity + 0.25 × acceptance)`, the weight of
a measure missing handed over to the others in proportion. The thresholds are the constants of
`TermScorer`, also given in the report (`thresholds`) and explained in the client.

Alerts: `unused` (no value), `few_examples` (fewer than 5), `low_diversity` (similarity above
0.95), `heterogeneous` (below 0.55), `often_declined` (acceptance below 50 %), `duplicate`.

## Probable duplicates

`DuplicateTermDetector` groups the terms that have the same normalized form (case, accents,
punctuation, word order, simple plural, leading zeros), are one letter apart from 5 characters,
or whose synonym or translation is the label or a translation of another term. Homonyms told apart
by their parent or their note are no duplicates, nor terms whose numbers differ ("Lot 1",
"Lot 2"). There is no comparison of every pair of terms: an index of the normalized forms, and
one of the forms with one character deleted (two forms one letter apart share one), give the
candidates.

## Index fields

The audit reads fields of the asset index:

- `attributeValues.validated` (boolean) and `attributeValues.originVendor`;
- `declinedValues` (nested: `definitionId`, `value`), the declined suggestions, loaded by page by
  `AssetIndexPreloader`. They are kept out of `attributeValues`, read by `GET /attributes`: a
  declined suggestion is no value of the asset. Declining a suggestion re-indexes its asset.

An existing asset index needs a populate for them: without it, the past validations and refusals
are missing from the counts. The stack migration `<YYYYMMDD>-databox-populate.sh` runs it on the
stacks it finds without `declinedValues` (see [Reindex of Databox](../Deployment/migrate.md#reindex-of-databox));
elsewhere, run `fos:elastica:populate --index=asset`.

## Report

`{id, listId, generatedAt, version, definitionCount, termCount, diversityMeasured, thresholds,
summary, terms, duplicates}`: `summary` counts the terms per alert; each term gives `id`, `value`,
`path` (its ancestors, placeholders left out), `depth`, `values`, `examples`, `accepted`,
`declined`, `similarity`, `diversity`, `acceptance`, `score`, `alerts`, and `removed` when it was
deleted or merged since the report; `duplicates` lists `{ids, reasons}` (`same_form`,
`one_letter`, `synonym`).

## Client

**Audit** on the "Manage list" screen (`/entity-lists/{id}/manage`) opens the panel: run (or run
again) the audit and follow its progress, then the summary (number of values per alert, a filter),
the formula, a table sortable on each measure, filtered by alert and by label, paginated, and the
probable duplicates with **Merge** (the merge dialog of the grid). The values removed since the
report are struck through.
