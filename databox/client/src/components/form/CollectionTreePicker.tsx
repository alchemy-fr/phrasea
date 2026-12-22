'use client';

import {useCallback, useEffect, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {
    ChevronRightIcon,
    FolderIcon,
    FolderPlusIcon,
    LayersIcon,
    XIcon,
} from 'lucide-react';
import type {Collection, Workspace} from '@/types/api';
import {EntityName} from '@/types/api';
import {
    useCollectionStore,
    useWorkspace,
    pagerKey,
    CollectionNode,
} from '@/features/collections/collectionStore';
import {
    isOnlyChildPager,
    mayHaveChildren,
    useAutoExpand,
} from '@/features/collections/tree/autoExpand';
import {useInfiniteScroll} from '@alchemy/ui/hooks/useInfiniteScroll';
import {Button} from '@alchemy/ui/ui/button';
import {Input} from '@alchemy/ui/ui/input';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {cn} from '@alchemy/ui/utils/cn';
import {iri} from '@/lib/utils/iri';
import {postCollection} from '@/lib/api/collections';

export type TreeSelection = {
    /** IRI of the selected workspace or collection */
    iri: string;
    workspaceId: string;
    collectionId?: string;
    label: string;
};

export type Capability = 'createAsset' | 'createCollection' | 'edit';

type Props = {
    value: TreeSelection | undefined;
    onChange: (selection: TreeSelection | undefined) => void;
    /** Only allow nodes with this capability */
    requireCapability?: Capability;
    /** Restrict to a workspace */
    workspaceId?: string;
    /** Disabled collection ids (and their descendants), e.g. the moved collection itself */
    disabledIds?: string[];
    allowWorkspace?: boolean;
    /** Allow creating a collection inline under the selected node */
    allowCreate?: boolean;
    /** Show the path of the selected node above the tree */
    showSelection?: boolean;
    className?: string;
};

/**
 * Path from the root collection to `id`, or undefined when an ancestor is not
 * in the store yet.
 */
function collectionPath(
    collections: Record<string, CollectionNode>,
    id: string
): CollectionNode[] | undefined {
    const path: CollectionNode[] = [];
    let node: CollectionNode | undefined = collections[id];
    while (node) {
        path.unshift(node);
        if (!node.parentId) {
            return path;
        }
        node = collections[node.parentId];
    }

    return undefined;
}

/**
 * Whether the user has this capability on the selected node, which is loaded
 * when not known yet: a selection not made in the tree (a default destination)
 * has not been filtered by `requireCapability`. Undefined without selection or
 * while the node is loading, false when it cannot be read.
 */
export function useSelectionCapability(
    selection: TreeSelection | undefined,
    capability: Capability
): boolean | undefined {
    const collectionId = selection?.collectionId;
    const workspaceId = collectionId ? undefined : selection?.workspaceId;
    const collection = useCollectionStore(s =>
        collectionId ? s.collections[collectionId] : undefined
    );
    const loadAscendants = useCollectionStore(s => s.loadAscendants);
    const workspace = useWorkspace(workspaceId);
    const workspaceResolved = useCollectionStore(
        s => !!workspaceId && !!s.workspacesResolved[workspaceId]
    );
    const [unreadableId, setUnreadableId] = useState<string>();
    const known = !!collection;

    useEffect(() => {
        if (!collectionId || known) {
            return;
        }
        let active = true;
        loadAscendants(collectionId).catch(() => {
            if (active) {
                setUnreadableId(collectionId);
            }
        });

        return () => {
            active = false;
        };
    }, [collectionId, known, loadAscendants]);

    if (collectionId) {
        if (collection) {
            return !collection.deleted && collection.capabilities[capability];
        }

        return unreadableId === collectionId ? false : undefined;
    }
    if (workspace) {
        return workspace.capabilities[capability];
    }

    return workspaceResolved ? false : undefined;
}

/**
 * Selectable workspace / collection tree used as destination picker.
 */
export function CollectionTreePicker({
    value,
    onChange,
    requireCapability,
    workspaceId,
    disabledIds = [],
    allowWorkspace = true,
    allowCreate = false,
    showSelection = false,
    className,
}: Props) {
    const workspaces = useCollectionStore(s => s.workspaces);
    const restrictedResolved = useCollectionStore(
        s => !!workspaceId && !!s.workspacesResolved[workspaceId]
    );
    const workspacesLoaded = useCollectionStore(s => s.workspacesLoaded);
    const workspacesLoading = useCollectionStore(s => s.workspacesLoading);
    const workspacesNext = useCollectionStore(s => s.workspacesNext);
    const loadWorkspaces = useCollectionStore(s => s.loadWorkspaces);
    const loadMoreWorkspaces = useCollectionStore(s => s.loadMoreWorkspaces);
    const collections = useCollectionStore(s => s.collections);
    // The workspace the picker is restricted to may be beyond the pages
    const restricted = useWorkspace(workspaceId);
    const scrollRef = useRef<HTMLDivElement>(null);
    const sentinelRef = useInfiniteScroll(
        scrollRef,
        () => void loadMoreWorkspaces(),
        !workspaceId && !!workspacesNext && !workspacesLoading
    );
    const loadAscendants = useCollectionStore(s => s.loadAscendants);
    // The collection selected when the picker opens is revealed: its
    // ancestors are expanded.
    const [revealId] = useState(value?.collectionId);
    const revealPath = revealId
        ? collectionPath(collections, revealId)
        : undefined;
    const revealKnown = !!revealPath;
    const revealIds = revealPath?.map(c => c.id) ?? [];

    useEffect(() => {
        if (!workspaceId) {
            void loadWorkspaces();
        }
    }, [workspaceId, loadWorkspaces]);

    useEffect(() => {
        if (revealId && !revealKnown) {
            loadAscendants(revealId).catch(() => undefined);
        }
    }, [revealId, revealKnown, loadAscendants]);

    const list = workspaceId ? (restricted ? [restricted] : []) : workspaces;
    const loading = workspaceId
        ? !restricted && !restrictedResolved
        : !workspacesLoaded;

    return (
        <div>
            {showSelection ? (
                <SelectionPath value={value} collections={collections} />
            ) : null}
            <div
                ref={scrollRef}
                className={cn(
                    'max-h-72 overflow-y-auto rounded-md border p-1',
                    className
                )}
            >
                {loading ? (
                    <div className="space-y-2 p-2">
                        <Skeleton className="h-5 w-1/2" />
                        <Skeleton className="h-5 w-2/3" />
                    </div>
                ) : null}
                {list.map(ws => (
                    <WorkspaceNode
                        key={ws.id}
                        workspace={ws}
                        value={value}
                        onChange={onChange}
                        requireCapability={requireCapability}
                        disabledIds={disabledIds}
                        allowWorkspace={allowWorkspace}
                        allowCreate={allowCreate}
                        defaultExpanded={
                            list.length === 1 ||
                            (!!revealId && value?.workspaceId === ws.id)
                        }
                        revealIds={revealIds}
                        revealId={revealId}
                    />
                ))}
                {workspaceId ? null : (
                    <div ref={sentinelRef} className="h-px" />
                )}
            </div>
        </div>
    );
}

function SelectionPath({
    value,
    collections,
}: {
    value: TreeSelection | undefined;
    collections: Record<string, CollectionNode>;
}) {
    const {t} = useTranslation();
    const workspace = useWorkspace(value?.workspaceId);
    if (!value) {
        return (
            <p
                className="mb-1.5 text-xs text-muted-foreground"
                data-testid="tree-picker-selection"
            >
                {t('tree_picker.no_selection', 'No destination selected')}
            </p>
        );
    }
    const names = value.collectionId
        ? (collectionPath(collections, value.collectionId)?.map(
              c => c.displayName ?? c.name
          ) ?? (value.label ? value.label.split(' / ') : []))
        : [];

    return (
        <p
            className="mb-1.5 flex flex-wrap items-center gap-1 text-xs font-medium"
            data-testid="tree-picker-selection"
        >
            <span className="inline-flex items-center gap-1">
                <LayersIcon className="size-3.5 text-muted-foreground" />
                {workspace?.displayName ?? workspace?.name}
            </span>
            {names.map((name, i) => (
                <span key={i} className="inline-flex items-center gap-1">
                    <ChevronRightIcon className="size-3 text-muted-foreground" />
                    <FolderIcon className="size-3.5 text-muted-foreground" />
                    {name}
                </span>
            ))}
        </p>
    );
}

function WorkspaceNode({
    workspace,
    value,
    onChange,
    requireCapability,
    disabledIds,
    allowWorkspace,
    allowCreate,
    defaultExpanded,
    revealIds,
    revealId,
}: Omit<Props, 'className' | 'workspaceId' | 'showSelection'> & {
    workspace: Workspace;
    defaultExpanded: boolean;
    disabledIds: string[];
    revealIds: string[];
    revealId?: string;
}) {
    const {t} = useTranslation();
    const {pagers, collections, loadChildren, loadMore} = useCollectionStore();
    const [expanded, setExpanded] = useState(defaultExpanded);
    const pager = pagers[pagerKey(workspace.id)];
    const selectable =
        allowWorkspace &&
        (!requireCapability || workspace.capabilities[requireCapability]);
    const selected = value?.workspaceId === workspace.id && !value.collectionId;

    useEffect(() => {
        if (expanded) {
            void loadChildren(workspace.id);
        }
    }, [expanded, workspace.id, loadChildren]);

    return (
        <div>
            <div
                className={cn(
                    'flex items-center rounded',
                    selected && 'bg-primary/10'
                )}
            >
                <button
                    type="button"
                    className="flex size-7 items-center justify-center text-muted-foreground"
                    aria-label={t('common.toggle_node', 'Content of {{name}}', {
                        name: workspace.displayName ?? workspace.name,
                    })}
                    aria-expanded={expanded}
                    onClick={() => setExpanded(e => !e)}
                >
                    <ChevronRightIcon
                        className={cn(
                            'size-4 transition-transform',
                            expanded && 'rotate-90'
                        )}
                    />
                </button>
                <button
                    type="button"
                    data-testid="tree-picker-workspace"
                    disabled={!selectable}
                    className={cn(
                        'flex min-w-0 flex-1 items-center gap-2 py-1 text-left text-sm font-medium',
                        selectable
                            ? 'hover:bg-accent/60'
                            : 'cursor-default text-muted-foreground'
                    )}
                    onClick={() =>
                        onChange(
                            selected
                                ? undefined
                                : {
                                      iri: iri(
                                          EntityName.Workspace,
                                          workspace.id
                                      ),
                                      workspaceId: workspace.id,
                                      label:
                                          workspace.displayName ??
                                          workspace.name,
                                  }
                        )
                    }
                >
                    <LayersIcon className="size-4 shrink-0" />
                    <span className="truncate">
                        {workspace.displayName ?? workspace.name}
                    </span>
                </button>
            </div>
            {expanded ? (
                <div>
                    {pager?.ids.map(id =>
                        collections[id] ? (
                            <CollectionTreeNode
                                key={id}
                                node={collections[id]}
                                depth={1}
                                onlyChild={isOnlyChildPager(pager)}
                                value={value}
                                onChange={onChange}
                                requireCapability={requireCapability}
                                disabledIds={disabledIds}
                                allowCreate={allowCreate}
                                disabledByAncestor={false}
                                revealIds={revealIds}
                                revealId={revealId}
                            />
                        ) : null
                    )}
                    {pager?.next ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="ml-7 h-7 text-xs"
                            onClick={() => loadMore(workspace.id)}
                            loading={pager.loading}
                        >
                            …
                        </Button>
                    ) : null}
                    {allowCreate && workspace.capabilities.createCollection ? (
                        <InlineCreate
                            workspaceId={workspace.id}
                            depth={1}
                            onCreated={c =>
                                onChange(toSelection(c, workspace.id))
                            }
                        />
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

export function toSelection(c: Collection, workspaceId: string): TreeSelection {
    return {
        iri: iri(EntityName.Collection, c.id),
        workspaceId,
        collectionId: c.id,
        label: c.absoluteDisplayName ?? c.displayName ?? c.name,
    };
}

function CollectionTreeNode({
    node,
    depth,
    onlyChild,
    value,
    onChange,
    requireCapability,
    disabledIds,
    allowCreate,
    disabledByAncestor,
    revealIds,
    revealId,
}: {
    node: CollectionNode;
    depth: number;
    onlyChild: boolean;
    value: TreeSelection | undefined;
    onChange: (s: TreeSelection | undefined) => void;
    requireCapability?: Capability;
    disabledIds: string[];
    allowCreate?: boolean;
    disabledByAncestor: boolean;
    revealIds: string[];
    revealId?: string;
}) {
    const {t} = useTranslation();
    const {pagers, collections, loadChildren, loadMore} = useCollectionStore();
    const [expanded, setExpanded] = useState(false);
    const rowRef = useRef<HTMLDivElement>(null);
    const isAncestorOfRevealed =
        node.id !== revealId && revealIds.includes(node.id);
    const isRevealed = node.id === revealId;

    useEffect(() => {
        if (isAncestorOfRevealed) {
            setExpanded(true);
        }
    }, [isAncestorOfRevealed]);

    useEffect(() => {
        if (isRevealed) {
            rowRef.current?.scrollIntoView?.({block: 'nearest'});
        }
    }, [isRevealed]);
    const pager = pagers[pagerKey(node.workspaceId, node.id)];
    const disabled = disabledByAncestor || disabledIds.includes(node.id);
    const selectable =
        !disabled &&
        !node.deleted &&
        (!requireCapability || node.capabilities[requireCapability]);
    const selected = value?.collectionId === node.id;
    const hasChildren = pager ? pager.ids.length > 0 || !pager.loaded : true;
    const canCreateHere =
        !!allowCreate && !!node.capabilities.createCollection && !disabled;
    const expandable = hasChildren || canCreateHere;
    const expand = useCallback(() => setExpanded(true), []);
    useAutoExpand(onlyChild && mayHaveChildren(node, pager), expand);

    useEffect(() => {
        if (expanded) {
            void loadChildren(node.workspaceId, node.id);
        }
    }, [expanded, node.workspaceId, node.id, loadChildren]);

    return (
        <div>
            <div
                ref={rowRef}
                className={cn(
                    'flex items-center rounded',
                    selected && 'bg-primary/10'
                )}
                style={{paddingLeft: depth * 12}}
            >
                <button
                    type="button"
                    data-testid="tree-picker-toggle"
                    className={cn(
                        'flex size-7 items-center justify-center text-muted-foreground',
                        !expandable && 'invisible'
                    )}
                    aria-label={t('common.toggle_node', 'Content of {{name}}', {
                        name: node.displayName ?? node.name,
                    })}
                    aria-expanded={expandable ? expanded : undefined}
                    onClick={() => setExpanded(e => !e)}
                >
                    <ChevronRightIcon
                        className={cn(
                            'size-4 transition-transform',
                            expanded && 'rotate-90'
                        )}
                    />
                </button>
                <button
                    type="button"
                    data-testid="tree-picker-collection"
                    disabled={!selectable}
                    className={cn(
                        'flex min-w-0 flex-1 items-center gap-2 py-1 text-left text-sm',
                        selectable
                            ? 'hover:bg-accent/60'
                            : 'cursor-default text-muted-foreground/60'
                    )}
                    onClick={() =>
                        onChange(
                            selected
                                ? undefined
                                : toSelection(node, node.workspaceId)
                        )
                    }
                >
                    <FolderIcon className="size-4 shrink-0" />
                    <span className="truncate">
                        {node.displayName ?? node.name}
                    </span>
                </button>
            </div>
            {expanded ? (
                <div>
                    {pager?.ids.map(id =>
                        collections[id] ? (
                            <CollectionTreeNode
                                key={id}
                                node={collections[id]}
                                depth={depth + 1}
                                onlyChild={isOnlyChildPager(pager)}
                                value={value}
                                onChange={onChange}
                                requireCapability={requireCapability}
                                disabledIds={disabledIds}
                                allowCreate={allowCreate}
                                disabledByAncestor={disabled}
                                revealIds={revealIds}
                                revealId={revealId}
                            />
                        ) : null
                    )}
                    {pager?.next ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="h-7 text-xs"
                            style={{marginLeft: (depth + 1) * 12 + 28}}
                            onClick={() => loadMore(node.workspaceId, node.id)}
                            loading={pager.loading}
                        >
                            …
                        </Button>
                    ) : null}
                    {canCreateHere ? (
                        <InlineCreate
                            workspaceId={node.workspaceId}
                            parentId={node.id}
                            depth={depth + 1}
                            onCreated={c =>
                                onChange(toSelection(c, node.workspaceId))
                            }
                        />
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function InlineCreate({
    workspaceId,
    parentId,
    depth,
    onCreated,
}: {
    workspaceId: string;
    parentId?: string;
    depth: number;
    onCreated: (c: Collection) => void;
}) {
    const {t} = useTranslation();
    const [editing, setEditing] = useState(false);
    const [name, setName] = useState('');
    const [loading, setLoading] = useState(false);
    const upsert = useCollectionStore(s => s.upsertCollection);

    const submit = async () => {
        if (!name.trim()) {
            return;
        }
        setLoading(true);
        try {
            const c = await postCollection({
                name: name.trim(),
                workspace: iri(EntityName.Workspace, workspaceId),
                parent: parentId
                    ? iri(EntityName.Collection, parentId)
                    : undefined,
            });
            upsert(c, workspaceId, true);
            onCreated(c);
            setEditing(false);
            setName('');
        } finally {
            setLoading(false);
        }
    };

    if (!editing) {
        return (
            <button
                type="button"
                className="flex items-center gap-2 py-1 text-xs text-muted-foreground hover:text-foreground"
                style={{paddingLeft: depth * 12 + 28}}
                onClick={() => setEditing(true)}
            >
                <FolderPlusIcon className="size-3.5" />{' '}
                {t('collections.new_collection', 'New collection')}
            </button>
        );
    }

    return (
        <div
            className="flex items-center gap-1 py-1"
            style={{paddingLeft: depth * 12 + 28}}
        >
            <Input
                autoFocus
                value={name}
                disabled={loading}
                onChange={e => setName(e.target.value)}
                onKeyDown={e => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        void submit();
                    } else if (e.key === 'Escape') {
                        setEditing(false);
                        setName('');
                    }
                }}
                placeholder={t('collections.new_collection', 'New collection')}
                aria-label={t(
                    'collections.new_collection_name',
                    'Name of the new collection'
                )}
                className="h-7 text-xs"
            />
            <Button
                variant="ghost"
                size="icon-xs"
                aria-label={t('common.cancel', 'Cancel')}
                onClick={() => setEditing(false)}
            >
                <XIcon />
            </Button>
        </div>
    );
}
