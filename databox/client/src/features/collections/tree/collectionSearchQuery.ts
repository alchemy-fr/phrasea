// As `App\Elasticsearch\QueryStringParser` reads it
const trashScope = /(^|\s)in:(all|trash)/;

/**
 * The `query` sent to the collection search: with the deleted collections,
 * `in:all` is added, alone when there is no text (every collection listed
 * flat). A scope the user typed is kept as is.
 */
export function collectionSearchQuery(
    text: string,
    showDeleted: boolean
): string {
    const query = text.trim();
    if (!showDeleted || trashScope.test(query)) {
        return query;
    }

    return query ? `${query} in:all` : 'in:all';
}
