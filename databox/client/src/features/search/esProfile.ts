type ProfileNode = {
    type?: string;
    description?: string;
    time_in_nanos?: number;
    children?: ProfileNode[];
};

type ProfileShard = {
    id?: string;
    searches?: {query?: ProfileNode[]; rewrite_time?: number}[];
    aggregations?: ProfileNode[];
    fetch?: ProfileNode;
};

export type ProfileGroup = 'query' | 'aggregation' | 'fetch';

export type ProfileRow = {
    key: string;
    group: ProfileGroup;
    label: string;
    depth: number;
    /** On the slowest shard */
    maxMs: number;
    /** Summed over the shards */
    totalMs: number;
};

export type ProfileSummary = {
    shards: number;
    rows: ProfileRow[];
};

/** Depth of the query tree shown: the clauses of a bool query and theirs */
const QUERY_MAX_DEPTH = 3;
const DESCRIPTION_MAX_LENGTH = 160;

/**
 * The time of each step of an Elasticsearch search profile (query clauses,
 * rewrite, aggregations, fetch phases) on the slowest shard and over every
 * shard. The steps are matched across the shards by their position in the
 * tree, which is the same on every shard for a given query.
 */
export function summarizeProfile(profile: object): ProfileSummary {
    const shards: ProfileShard[] =
        (profile as {shards?: ProfileShard[]}).shards ?? [];
    const rows = new Map<string, ProfileRow>();

    const add = (
        key: string,
        group: ProfileGroup,
        label: string,
        depth: number,
        nanos: number
    ) => {
        const ms = nanos / 1_000_000;
        const row = rows.get(key);
        if (row) {
            row.maxMs = Math.max(row.maxMs, ms);
            row.totalMs += ms;
        } else {
            rows.set(key, {key, group, label, depth, maxMs: ms, totalMs: ms});
        }
    };

    const walk = (
        node: ProfileNode,
        key: string,
        group: ProfileGroup,
        depth: number,
        maxDepth: number
    ) => {
        add(key, group, nodeLabel(node), depth, node.time_in_nanos ?? 0);
        if (depth < maxDepth) {
            node.children?.forEach((child, i) =>
                walk(child, `${key}.${i}`, group, depth + 1, maxDepth)
            );
        }
    };

    for (const shard of shards) {
        let rewrite = 0;
        shard.searches?.forEach((search, si) => {
            rewrite += search.rewrite_time ?? 0;
            search.query?.forEach((node, qi) =>
                walk(node, `query.${si}.${qi}`, 'query', 0, QUERY_MAX_DEPTH)
            );
        });
        add('rewrite', 'query', 'rewrite', 0, rewrite);
        shard.aggregations?.forEach((node, i) =>
            walk(node, `aggregation.${i}`, 'aggregation', 0, 0)
        );
        if (shard.fetch) {
            walk(shard.fetch, 'fetch', 'fetch', 0, 1);
        }
    }

    return {shards: shards.length, rows: [...rows.values()]};
}

function nodeLabel({type, description}: ProfileNode): string {
    if (!description) {
        return type ?? '?';
    }
    const text =
        description.length > DESCRIPTION_MAX_LENGTH
            ? `${description.slice(0, DESCRIPTION_MAX_LENGTH)}…`
            : description;

    return type ? `${type} ${text}` : text;
}
