---
title: 'Search suggestions'
---

# Search suggestions

`GET /assets/suggest?query=par` feeds the search bar autocomplete. It returns, in this order:

1. distinct attribute values matching the query, most frequent first
   (`t` is the attribute definition ID, `tName` its display name, `locale` the locale of the
   values when the attribute is localized);
2. collection and asset names (`t` is `collection` or `asset`, `tId` the item ID).

The locale of the user comes from the request headers (`X-Data-Locale`, then `Accept-Language`),
resolved per workspace like the facets do (`LocaleContext::getBestWorkspaceLocale()`).

## Attribute values

Every document of the `asset` index carries a `suggestions` nested field, built by
`AssetPostTransformListener` from the asset attributes:

```json
"suggestions": [
  {"definitionId": "<city>", "locale": "fr", "value": "Paris"},
  {"definitionId": "<city>", "locale": "_", "value": "Parc"},
  {"definitionId": "<country>", "entityId": "<e1>", "locale": "_", "value": "Germany"},
  {"definitionId": "<country>", "entityId": "<e1>", "locale": "fr", "value": "Allemagne"},
  {"definitionId": "<country>", "entityId": "<e1>", "locale": "en", "value": "Germany"}
]
```

There is one entry per distinct (definition, locale, value) of the asset, for the attribute types
supporting suggestions (text, keyword, entity, IP) and values up to 300 characters:

- translatable text and keyword values keep the workspace locale of their attribute, `_` when
  untranslated; non-translatable definitions are always stored under `_`;
- entities get one label per suggestion locale of the workspace (enabled locales, fallback locales
  and `_`): their translation for the locale, falling back to the base label. The attribute entity
  handlers keep these labels in sync when an entity is renamed, translated, merged or deleted.

`SuggestionSearch` runs, on the asset index, a `nested` aggregation with a `filter` and a
`multi_terms` (`definitionId` + `value`) sub-aggregation:

- **permissions**: the query carries the same filters as the asset search (ACL, attribute filter rules,
  not deleted, accepted status), and only the definitions flagged `suggest` that the user is allowed
  to read are aggregated;
- **locale**: per definition, the aggregated nested documents are restricted to the user's best
  workspace locale plus `_` for translatable text and keyword attributes, to the best workspace
  locale only for entities (hence exactly one label per entity), and to `_` for the other
  definitions. Values in other locales are never suggested;
- **deduplication**: one bucket per (definition, value), whose `doc_count` is the number of visible
  assets holding the value; the `fr` and `_` copies of the same value merge into one suggestion;
- the `filter` sub-aggregation, inside the nested one, keeps only the nested documents matching the
  query, so a multi-valued attribute does not leak its other values.

The highlight of each value comes from a `top_hits` sub-aggregation.

## Search menu: recent searches and popular terms

On focus, the search bar opens a panel in columns: the popular terms while the input is empty, or
the suggestions above for the text typed, then the recent searches of the user (filtered by that
text). While a `field:` filter is typed, only the values of that field are listed.

The API returns one item per (definition, value): the client lists a value once, with the attributes
holding it (one per slug, whatever the workspaces). Picking the line searches the value as a quoted
text; picking one of its attributes adds the condition `slug IS "value"` instead.

Keyboard: ↑/↓ move in a column, ←/→ change column once an item is highlighted, Tab and Shift+Tab go
through the attributes of the highlighted line, Enter applies.

- **Recent searches** (`/recent-searches`, signed-in users only) are stored in the database, so
  that they follow the user from one device to another. The client records each search it runs
  (`POST /recent-searches`: text, conditions and sort) when it has a text or an active condition.
  The same text with the same conditions (in the same order, inversion and activation included,
  whatever the sort) is one entry, moved to the top when searched again. Only the 50 most recent
  entries of a user are kept. A user only reads and deletes their own entries
  (`DELETE /recent-searches/{id}`, `POST /recent-searches/clear`). Picking an entry replays the
  whole search: text, conditions and sort.
- **Popular terms** (`GET /assets/popular-terms`) are the most frequent values of the attributes
  with suggestions enabled, among the assets the user can see: the attribute values aggregation
  above without a query, with the same permissions (ACL, asset policies, readable definitions).
  Nothing is logged to compute them. Picking one searches it as a quoted text.

## Caveats

- Changing the `enabledLocales` or `localeFallbacks` of a workspace requires re-populating its assets
  (as for the `attrs` field): the entity labels are indexed for the locales known at indexing time.
- An asset holding the same value both translated and untranslated counts twice in the ordering of
  that value; the count is never displayed.
- Elasticsearch caps the nested documents of an asset (`index.mapping.nested_objects.limit`,
  10 000 by default): each entity value costs one entry per workspace locale.

## Orphan `attribute` indices

The attribute values are indexed in the `suggestions` field of the `asset` index; there is no
dedicated `attribute` index. On an instance whose Elasticsearch still holds `attribute` indices:

1. re-populate the `asset` index so that the documents get their `suggestions` field:

   ```bash
   bin/console fos:elastica:populate --index=asset
   ```

2. delete the orphan `attribute` indices (`<ELASTICSEARCH_INDEX_PREFIX>attribute_<env>*`), for instance:

   ```bash
   curl -X DELETE "${ELASTICSEARCH_URL}/${ELASTICSEARCH_INDEX_PREFIX}attribute_prod*"
   ```
