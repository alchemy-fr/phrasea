import type {FacetBucket} from '@/types/api';
import {resolveBucket} from './buckets';

export type BucketNode = {
    bucket: FacetBucket;
    value: string;
    children: BucketNode[];
};

/**
 * Nests the buckets of a facet under their parent (`item.parentId`, set for the
 * collections and for the entities of a hierarchical list). A bucket whose parent is not
 * among the buckets stays at the top. The order of the buckets is kept.
 */
export function buildBucketTree(buckets: FacetBucket[]): BucketNode[] {
    const nodes = new Map<string, BucketNode>();
    for (const bucket of buckets) {
        const value = String(resolveBucket(bucket).value);
        nodes.set(value, {bucket, value, children: []});
    }

    const roots: BucketNode[] = [];
    for (const node of nodes.values()) {
        const parent = nodes.get(getParentId(node.bucket) ?? '');
        if (parent && parent !== node) {
            parent.children.push(node);
        } else {
            roots.push(node);
        }
    }

    return roots;
}

export function isBucketTree(nodes: BucketNode[]): boolean {
    return nodes.some(n => n.children.length > 0);
}

/** The node or one of its descendants matches */
export function someInBranch(
    node: BucketNode,
    predicate: (value: string) => boolean
): boolean {
    return (
        predicate(node.value) ||
        node.children.some(c => someInBranch(c, predicate))
    );
}

/**
 * Whether a node is opened from the start: to show a selected descendant, or
 * to go down to the first actual choice (it is alone at its level, or has a
 * single child).
 */
export function isInitiallyOpen(
    node: BucketNode,
    siblings: BucketNode[],
    isSelected: (value: string) => boolean
): boolean {
    return (
        node.children.length > 0 &&
        (siblings.length === 1 ||
            node.children.length === 1 ||
            node.children.some(c => someInBranch(c, isSelected)))
    );
}

function getParentId(bucket: FacetBucket): string | undefined {
    const parentId = resolveBucket(bucket).item?.parentId;

    return typeof parentId === 'string' ? parentId : undefined;
}
