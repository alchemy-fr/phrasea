# Entity hierarchies

The values of an entity list (`AttributeEntity`) can be organized in a forest: every entity
without parent is at the top level (depth 0), and any entity can take children. Entity
attributes are then bound to levels of that forest: Continent, Country, Region, City,
District and Street all use the same "Geography" list, each one at its own depth, while
a "Place" attribute may accept any level from Country to City.
Selecting a deep value fills the levels above it (City = Paris fills Region, Country
and Continent), while a general level can still be entered alone (Country without City).

Nothing changes for lists without a hierarchy, nor for the attributes not bound to one.

## Model

| Object                | Field                     | Role                                                                              |
|-----------------------|---------------------------|-----------------------------------------------------------------------------------|
| `AttributeEntity`     | `parent`                  | Single parent; null at the top level.                                             |
|                       | `hierarchyDepth`          | Absolute depth, maintained by the API; 0 = no parent.                             |
|                       | `placeholder`             | Fills an empty level; never proposed nor written in an attribute.                 |
|                       | `position`                | Order among the siblings.                                                         |
| `AttributeDefinition` | `entityHierarchyDepthMin` | Lowest level whose entities the attribute accepts (included). Null: no bound.     |
|                       | `entityHierarchyDepthMax` | Deepest level whose entities the attribute accepts (included). Null: no bound.    |
|                       |                           | Both null: any entity of the list (not bound to the hierarchy).                   |
|                       | `autoFillParents`         | A value fills the attributes bound to the ancestor levels.                        |

**Same concept, same depth.** All the entities of a concept (every street) are at the
same absolute depth, whatever their branch. When a level is missing in a branch (no
district in Tours), a placeholder entity fills it:

```
Monde (0) ─ Europe (1) ─ France (2) ─ Île-de-France (3) ─ Paris (4) ─ 16e (5) ─ Rue Victor Hugo (6)
                                   └─ Indre-et-Loire (3) ─ Tours (4) ─ [empty level] (5) ─ Rue Victor Hugo (6)
```

Integrity (validated by the API on every creation and move): the parent belongs to the
same list, no cycle, an entity having children cannot be removed nor merged. An entity is
placed at most once (it has a single `parent` column).

A flat list is a forest of single entities at depth 0: lists can be organized progressively.

### The `isHierarchy` flag

`EntityList.isHierarchy` (false by default, stored in its `options`) allows the hierarchy:

- Off, the list takes no hierarchy: a `parent` or a `placeholder` is a violation (422), an
  indented tabulated thesaurus and the hierarchy CSV import are rejected (400), and an attribute
  definition cannot be bound to depths (400). The client shows the table only, without the
  hierarchy and thesaurus actions, nor the depth fields of the definitions.
- Turned off (PATCH), the list is flattened at once by `EntityListFlattener` (in the request,
  plain DQL, then reindexing): every entity at the top level, the placeholders deleted, the definitions of the
  list unbound (`entityHierarchyDepthMin/Max` null, no `autoFillParents`) and the values filled
  by the hierarchy (origin `hierarchy`) removed from the assets. The client asks for a
  confirmation when a hierarchy exists.
- The migration flagged the lists having a hierarchy already; a workspace template without the
  flag gets it when one of its entities has a parent.

### Client

The values of a hierarchical list open as an explorer (`EntityGrid`): the tree on the left, in a
pane resized by its handle (width remembered on the device, `useResizablePanel('entity-tree')`),
and on the right the table of the direct children of the selected node — the top level when the
root (the name of the list) is selected. Both panes scroll horizontally when their content is
wider. The table keeps its filters, inline edition and moderation; a row added there is created
under the selected node. The "+" of a node (or of the root, for the top level) opens the value
form, which recalls the path of the new value and can create an empty level (placeholder) under a node;
the hierarchy has no other "New value" button. A list without the flag only has the table, of every value.

A search hides the tree: the table then lists the matches of every level. An arrow before each
result goes back to the tree, on the level holding it: its parent is selected, the ancestors above
are opened (`ancestorIds` of the listing, placeholders included, unlike `path`) and the search is cleared.

The search results have a `path` column (the ancestors, placeholders left out) after the value; the label
above the table of a node gives its whole path.
The columns menu of the toolbar (`EntityColumnsMenu`) hides the path, the note, the usage, the update date and each
locale; one option hides the synonyms of every locale, and those of a hidden locale are hidden with it.
The choice is remembered per list on the device.

In the attribute editor, a field bound to a hierarchical list (or to depths of a hierarchy) picks its value with
`HierarchyEntitySelect`. With an empty search, it browses the whole hierarchy one level at a time, as a flat list:
only the arrow of an entity (or Right on the highlighted one) opens its level, and the button above the list (or
Left / Backspace in the empty search) goes back up. The entities that cannot be picked (placeholders, depths out of
the bounds, including the levels below the deepest accepted depth) are greyed out and a click on them does nothing.
A field already filled opens on the level of its value (its ancestors, placeholders included), highlighted.

The suggestions of the search bar browse such a field the same way (`useSearchSuggestions`, `fetchHierarchyValues`):
after `field:`, the top level, an arrow (or Right) opening the level of a value and a first row (or Left) going back
up; with a value typed, the matches in the order of the hierarchy, with their path. Any level may be picked there, a
parent matching the values of its descendants; an empty level (placeholder) is only opened.
With a search, it lists every match the definition accepts, in the order of the hierarchy, with its path.

## API

- `POST /attribute-entities` `{"list": …, "value": …, "parent": "/attribute-entities/{id}", "placeholder": false}`.
- `PATCH /attribute-entities/{id}` `{"parent": …, "position": n}`: moves a branch (`"parent": null`:
  to the top level); the depth of the whole subtree is shifted (`EntityHierarchyManager`).
- `GET /attribute-entities/{id}/hierarchy-impact`: entities of the branch, attribute values referencing
  them on the assets the user can read (and how many were entered by users), bound definitions — shown
  before a move.
- `GET /attribute-entities` parameters: `parent` (children, by position), `depth` (`0`: the top
  level), `branch` (descendants), `placeholder`, and `definition`, which applies the depth range of a
  definition and excludes the placeholders. Each entity has `parentId`, `hierarchyDepth`,
  `placeholder`, `childCount`, `ancestorIds` (from the parent up, placeholders included) and `path`
  (the ancestors, placeholders left out), which tells
  homonyms apart: "Rue Victor Hugo — 16e / Paris / Île-de-France".
  With `query`, `order[hierarchy]=asc` lists the matches in the order of the hierarchy (each entity before its
  children, the siblings by position) instead of their relevance: the IDs of the first 10000 matches are sorted in
  SQL (`AttributeEntityRepository::sortInHierarchyOrder()`), then each page loads its entities.
- `POST /entity-lists/{id}/hierarchy-import` `{"data": "<csv>", "dryRun": true}`: places the entities
  from a CSV `entity_external_id,parent_external_id` (empty parent: the top level). An unknown entity is created,
  its key becoming its external ID: a `value` is then required, or `placeholder` at 1 for an empty level; a parent
  may come after its children in the file. The children of a
  parent take the order of the rows, before the siblings the file does not place there (in their former order).
  The columns of the values CSV (`value`, `emoji`, `color`, `status`, `translation_<locale>`), when present, update
  the entity: an empty value keeps it, an empty translation removes it, the locales without column are kept; the
  synonyms are never changed, `placeholder` is only read on a creation. The export has the same columns (no `id`
  nor `external_id`: the key column is the external ID, or the ID of an entity without one).
  Answers `{applied, created, rejected: [{line, entity, reason}]}`; duplicates, cycles, unknown parents and invalid
  values (the row is not applied at all) are rejected, and so are the rows placed under an entity whose creation
  was rejected.
  The same CSV is also an import format, `hierarchy_csv` (`HierarchyCsvImporter`), run in the background (see
  below): the rejected rows are skipped, and a file of which no row applies answers 400 with their reasons. The
  import dialog reads a file (previewed on its first 50 lines), checks it with the dry run, then imports it that
  way.
- `POST /entity-lists/{id}/hierarchy-export`: the same CSV with every column of the values export and
  `placeholder`, depth first from every entity of the top level, the siblings in their order: importing it back
  keeps that order.

## Tabulated thesaurus

`POST /entity-lists/{id}/import` and `/export` with `"format": "thesaurus"` read and write the whole forest
as text, one entity per line, indented under its parent (tabs on export; tabs or spaces on import, as long as
they are consistent):

```
animal
    mammifère [fr]; mammal [en]
        {#ff0000} chien [fr] ; dog [en]
        ! {#00F800} cat [en]; chat [fr]
    oiseau [fr]
        ? pigeon
object [en] ; objet [fr]
    table
```

- A leading `?` makes the entity pending, `!` rejected; approved otherwise. `{#rrggbb}` is its color.
- Terms are separated by `;`; `term [locale]` is a translation, the next terms in the same locale are its
  synonyms. The value is the first term without locale, else the first term; the next terms without locale
  are synonyms.
- `defaultLocale` (import only) gives a locale to the terms without one: the first one is also the translation
  in that locale (a synonym if a term of that locale comes before it), the next ones are synonyms in that locale.
- Several colors on a line are a syntax error (as an indentation matching no upper level, or a line without
  term): the import is rejected (400) with every error and its line.
- The export writes each translation followed by its synonyms in its locale. A synonym in a locale without
  translation is read back as the translation.
- A line updates the entity of the same value under the same parent, else the only entity of that value in the
  list (moved there with its branch), else a new one. Its status follows the line; its color, translations and
  synonyms are added. Siblings take the order of the file. A leaf (a line without children) is ignored, status, color
  and terms included, when its level has a parent written exactly the same (indentation and trailing spaces aside)
  or a previous such leaf: only parents can be duplicated.

The format lives in `TabulatedThesaurus`; `TabulatedThesaurusImporter`/`Exporter` plug it into the import and
export formats.

### Background import

`POST /entity-lists/{id}/import` (every format) only checks the data — a syntax error still answers 400 — and
queues an `import_entities` `OperationTask` (`ImportEntitiesTask`, run by the worker): a large thesaurus outlasts
an HTTP request. It answers `202 {taskId}`; `GET /entity-lists/{id}/import-tasks/{taskId}` (EDIT on the list)
gives `{status, output, progress, itemTotal}`, `output` holding the error of a failed import (e.g. the invalid entities, by line).
The imported data is dropped from the task payload once handled. The client polls it until the task completes
or fails.

The thesaurus import reports its progress in the task (`progress`/`itemTotal`, also answered by the polling): every
line is checked first (the first half), then the entities are written by batches of 500, each one committed (the
second half). The hierarchy CSV reports the entities written, by batches of 200, in a single transaction. The import dialogs show it as a progress bar (indeterminate for the formats not reporting it).
An invalid entity still rejects the whole import before anything is written; only a database failure in the middle
leaves a partial import, which importing the same file again completes.

## Upward filling

`HierarchyAttributeFiller`. For each asset, the values of the definitions having `autoFillParents`
(the *sources*, any origin but `hierarchy`) walk up the tree; every other definition of the list is
filled with the closest ancestor within its depth range (Paris fills a Place bound to levels 1 to 3 with
Île-de-France). A value of another origin holding a farther ancestor of that range (Place = France) is
consistent: it is kept, and nothing is filled. Multi-valued sources fill multi-valued parents, deduplicated by entity
(Paris + Rome give France + Italie). Filled values get the `hierarchy` origin.

The `hierarchy` values follow their sources: they are added, updated and removed when the sources
change. A value of another origin is never overwritten silently. A single-valued attribute holding
another value than the expected ancestor is a **conflict**:

| `hierarchyConflict` | Behavior                                                                                           |
|---------------------|----------------------------------------------------------------------------------------------------|
| `reject` (default)  | 422, a violation per attribute (code `hierarchy_conflict`, path `hierarchy.<definition ID>`).      |
| `replace`           | The values written by the request win: Paris selected while Country holds Belgique replaces it;    |
|                     | Country changed from France to Italie removes Region = Île-de-France and City = Paris.             |

A single-valued parent cannot hold several expected parents (Paris and Rome): always rejected.

The strategy is a field of the attribute batch updates (`POST /assets/{id}/attributes`,
`POST /attributes/batch-update`), which fill the hierarchy synchronously, in the same transaction.
The client asks for confirmation on a conflict and sends the update again with `replace`.

The other writes (single attribute API, upload form, initial values, workflows…) are caught by
`HierarchyAttributeListener`, which recomputes the asset asynchronously (`FillAssetsHierarchy`):
missing parents are filled, `hierarchy` values follow, user values are kept and the remaining
conflicts are logged.

## Provenance

The origin of an attribute value (`Attribute::$origin`) tells the filled values apart:

| Origin                     | Meaning                     | On a recompute                      |
|----------------------------|-----------------------------|-------------------------------------|
| `human`                    | Entered by a user           | Kept, conflicts reported            |
| `hierarchy`                | Filled from a deeper value  | Updated or removed                  |
| `machine`, `initial`       | Integrations, imports       | Kept, conflicts reported            |

A filled value edited by a user takes the origin of the edit (`human`).

## Hierarchy changes and indexing

Moving an entity (or changing the binding of a definition) dispatches `EntityHierarchyChanged`: the
moved entities and their subtree are indexed again (parent, depth and ancestors of the
`attribute_entity` index), and the assets holding one of them are recomputed in chunks
(`FillAssetsHierarchy`) and indexed again. Only these assets are touched; a definition change
recomputes the assets holding a value of the list.

Search and facets need nothing specific: filled values are real attributes.

**Upgrade:** the `attribute_entity` index gets new fields (`parentId`, `ancestorIds`, `depth`,
`placeholder`). Populate it again once deployed (`bin/console fos:elastica:populate --index=attribute_entity`),
otherwise the search-as-you-type of hierarchical attributes finds nothing.

**Upgrade (forest):** `Version20261103100000` drops `entity_list.root_entity_id` and gives every
entity without parent the depth 0 (the former unclassified entities join the top level, the former
roots stay at 0). Populate `attribute_entity` and `asset` again: the depths and the indexed branches
change (the former roots now appear in the paths and the branches).

**Upgrade (depth range):** `Version20261104100000` turns `entity_hierarchy_depth` into
`entity_hierarchy_depth_min` = `entity_hierarchy_depth_max` (same behavior) and drops
`entity_hierarchy_branch_id`: the attributes restricted to a branch accept every entity of their levels.
The workspace templates exported with `entityHierarchyDepth` are still imported.
