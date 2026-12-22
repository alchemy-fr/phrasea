import {beforeEach, describe, expect, it, vi} from 'vitest';
import {
    act,
    fireEvent,
    render,
    renderHook,
    screen,
    waitFor,
} from '@testing-library/react';
import type {ComponentProps} from 'react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Collection, Workspace} from '@/types/api';
import {
    pagerKey,
    useCollectionStore,
    type CollectionNode,
} from '@/features/collections/collectionStore';
import {
    CollectionTreePicker,
    useSelectionCapability,
    type TreeSelection,
} from './CollectionTreePicker';

const capabilities = {createAsset: true, createCollection: true};

function workspace(id: string): Workspace {
    return {id, name: `WS ${id}`, capabilities} as unknown as Workspace;
}

function node(id: string, parentId?: string): CollectionNode {
    return {
        id,
        name: `Col ${id}`,
        workspaceId: 'w1',
        parentId,
        capabilities,
    } as unknown as CollectionNode;
}

function pager(ids: string[]) {
    return {ids, loading: false, loaded: true};
}

const selection: TreeSelection = {
    iri: '/collections/c2',
    workspaceId: 'w1',
    collectionId: 'c2',
    label: '',
};

function renderPicker(
    props: Partial<ComponentProps<typeof CollectionTreePicker>> = {}
) {
    act(() => {
        render(
            <I18nextProvider i18n={createI18n('en')}>
                <CollectionTreePicker
                    value={selection}
                    onChange={() => undefined}
                    showSelection
                    {...props}
                />
            </I18nextProvider>
        );
    });
}

describe('CollectionTreePicker', () => {
    beforeEach(() => {
        useCollectionStore.setState({
            workspaces: [workspace('w1'), workspace('w2')],
            workspacesById: {w1: workspace('w1'), w2: workspace('w2')},
            workspacesNext: undefined,
            workspacesLoaded: true,
            workspacesResolved: {},
            collections: {},
            pagers: {},
            loadChildren: vi.fn(async () => undefined),
        });
    });

    it('reveals the selected collection and shows its path', () => {
        useCollectionStore.setState({
            collections: {c1: node('c1'), c2: node('c2', 'c1')},
            pagers: {
                [pagerKey('w1')]: pager(['c1']),
                [pagerKey('w1', 'c1')]: pager(['c2']),
            },
        });
        renderPicker();

        expect(
            screen
                .getAllByTestId('tree-picker-collection')
                .map(e => e.textContent)
        ).toEqual(['Col c1', 'Col c2']);
        expect(screen.getByTestId('tree-picker-selection').textContent).toBe(
            'WS w1Col c1Col c2'
        );
    });

    it('names its chevrons after their node and tells their state', () => {
        useCollectionStore.setState({
            collections: {c1: node('c1')},
            pagers: {
                [pagerKey('w1')]: pager(['c1']),
                [pagerKey('w1', 'c1')]: pager([]),
            },
        });
        renderPicker({value: undefined, allowCreate: false});
        const workspaceToggle = screen.getByRole('button', {
            name: 'Content of WS w2',
        });
        expect(workspaceToggle.getAttribute('aria-expanded')).toBe('false');
        fireEvent.click(workspaceToggle);
        expect(workspaceToggle.getAttribute('aria-expanded')).toBe('true');
        expect(workspaceToggle.getAttribute('aria-label')).toBe(
            'Content of WS w2'
        );

        const first = screen.getByRole('button', {name: 'Content of WS w1'});
        if (first.getAttribute('aria-expanded') === 'false') {
            fireEvent.click(first);
        }
        // Nothing to open: no state
        expect(
            screen
                .getByTestId('tree-picker-toggle')
                .getAttribute('aria-expanded')
        ).toBeNull();
    });

    it('loads the ascendants of a selected collection missing from the store', async () => {
        const loadAscendants = vi.fn(async () => {
            useCollectionStore.setState({
                collections: {c1: node('c1'), c2: node('c2', 'c1')},
            });

            return {} as Collection;
        });
        useCollectionStore.setState({
            loadAscendants,
            pagers: {
                [pagerKey('w1')]: pager(['c1']),
                [pagerKey('w1', 'c1')]: pager(['c2']),
            },
        });
        renderPicker();

        expect(loadAscendants).toHaveBeenCalledWith('c2');
        expect(
            (await screen.findAllByTestId('tree-picker-collection')).map(
                e => e.textContent
            )
        ).toEqual(['Col c1', 'Col c2']);
    });

    it('resolves the workspace it is restricted to by id', async () => {
        const ensureWorkspaces = vi.fn(async (ids: string[]) => {
            useCollectionStore.setState(s => ({
                workspacesById: {
                    ...s.workspacesById,
                    ...Object.fromEntries(ids.map(id => [id, workspace(id)])),
                },
            }));
        });
        useCollectionStore.setState({
            ensureWorkspaces,
            pagers: {[pagerKey('w9')]: pager([])},
        });
        renderPicker({value: undefined, workspaceId: 'w9'});

        expect(ensureWorkspaces).toHaveBeenCalledWith(['w9']);
        expect(await screen.findByText('WS w9')).toBeTruthy();
        expect(screen.queryByText('WS w1')).toBeNull();
    });

    it('loads the next workspaces at the end of the tree', () => {
        const observers: IntersectionObserverCallback[] = [];
        globalThis.IntersectionObserver = class {
            constructor(cb: IntersectionObserverCallback) {
                observers.push(cb);
            }
            observe() {}
            disconnect() {}
        } as unknown as typeof IntersectionObserver;
        const loadMoreWorkspaces = vi.fn(async () => undefined);
        useCollectionStore.setState({
            workspacesNext: '/workspaces?page=2',
            loadMoreWorkspaces,
        });
        renderPicker({value: undefined});

        act(() =>
            observers.forEach(cb =>
                cb(
                    [{isIntersecting: true} as IntersectionObserverEntry],
                    {} as IntersectionObserver
                )
            )
        );
        expect(loadMoreWorkspaces).toHaveBeenCalled();
    });

    describe('a collection already loaded without children', () => {
        beforeEach(() => {
            useCollectionStore.setState({
                workspaces: [workspace('w1')],
                collections: {c1: node('c1')},
                pagers: {
                    [pagerKey('w1')]: pager(['c1']),
                    [pagerKey('w1', 'c1')]: pager([]),
                },
            });
        });

        it('can be expanded to create a sub-collection when allowCreate is set', () => {
            renderPicker({value: undefined, allowCreate: true});

            const toggle = screen.getByTestId('tree-picker-toggle');
            expect(toggle.className).not.toContain('invisible');
            // Only the workspace-level entry is visible before expanding
            expect(screen.getAllByText('New collection')).toHaveLength(1);

            act(() => {
                fireEvent.click(toggle);
            });

            expect(screen.getAllByText('New collection')).toHaveLength(2);
        });

        it('hides its toggle when creation is not allowed', () => {
            renderPicker({value: undefined});

            expect(
                screen.getByTestId('tree-picker-toggle').className
            ).toContain('invisible');
        });
    });

    describe('useSelectionCapability', () => {
        function renderCapability(value: TreeSelection | undefined) {
            return renderHook(() =>
                useSelectionCapability(value, 'createAsset')
            ).result;
        }

        const workspaceSelection: TreeSelection = {
            iri: '/workspaces/w1',
            workspaceId: 'w1',
            label: '',
        };

        const fullCapabilities = {
            createCollection: true,
            edit: true,
            delete: true,
            editPermissions: true,
        };

        it.each([true, false])(
            'reads the capability of a known collection (%s)',
            createAsset => {
                const loadAscendants = vi.fn();
                useCollectionStore.setState({
                    loadAscendants,
                    collections: {
                        c2: {
                            ...node('c2'),
                            capabilities: {...fullCapabilities, createAsset},
                        },
                    },
                });

                expect(renderCapability(selection).current).toBe(createAsset);
                expect(loadAscendants).not.toHaveBeenCalled();
            }
        );

        it.each([true, false])(
            'reads the capability of a workspace (%s)',
            createAsset => {
                useCollectionStore.setState({
                    workspacesById: {
                        w1: {
                            ...workspace('w1'),
                            capabilities: {...fullCapabilities, createAsset},
                        },
                    },
                });

                expect(renderCapability(workspaceSelection).current).toBe(
                    createAsset
                );
            }
        );

        it('is unknown without selection', () => {
            expect(renderCapability(undefined).current).toBeUndefined();
        });

        it('is unknown until the collection is loaded', () => {
            const loadAscendants = vi.fn(async () => ({}) as Collection);
            useCollectionStore.setState({loadAscendants});
            const result = renderCapability(selection);
            expect(result.current).toBeUndefined();

            act(() => {
                useCollectionStore.setState({collections: {c2: node('c2')}});
            });
            expect(result.current).toBe(true);
            expect(loadAscendants).toHaveBeenCalledExactlyOnceWith('c2');
        });

        it('is false when the collection cannot be read', async () => {
            useCollectionStore.setState({
                loadAscendants: vi.fn(async () => {
                    throw new Error('Forbidden');
                }),
            });
            const result = renderCapability(selection);

            await waitFor(() => expect(result.current).toBe(false));
        });

        it('is false when the workspace is not found', () => {
            useCollectionStore.setState({
                workspacesById: {},
                workspacesResolved: {w1: true},
                ensureWorkspaces: vi.fn(async () => undefined),
            });

            expect(renderCapability(workspaceSelection).current).toBe(false);
        });
    });

    describe('only child collections', () => {
        beforeEach(() => {
            useCollectionStore.setState({
                workspaces: [workspace('w1')],
                workspacesById: {w1: workspace('w1')},
            });
        });

        function visibleCollections() {
            return screen
                .queryAllByTestId('tree-picker-collection')
                .map(e => e.textContent);
        }

        function isExpanded(toggle: HTMLElement) {
            return toggle.innerHTML.includes('rotate-90');
        }

        it('expands in cascade down to the first level without a single child', () => {
            useCollectionStore.setState({
                collections: {
                    c1: node('c1'),
                    c2: node('c2', 'c1'),
                    c3: node('c3', 'c2'),
                },
                pagers: {
                    [pagerKey('w1')]: pager(['c1']),
                    [pagerKey('w1', 'c1')]: pager(['c2']),
                    [pagerKey('w1', 'c2')]: pager(['c3']),
                    [pagerKey('w1', 'c3')]: pager([]),
                },
            });
            renderPicker({value: undefined, allowCreate: true});

            expect(visibleCollections()).toEqual([
                'Col c1',
                'Col c2',
                'Col c3',
            ]);
            expect(
                screen.getAllByTestId('tree-picker-toggle').map(isExpanded)
            ).toEqual([true, true, false]);
            // The workspace, c1 and c2 entries; not c3's
            expect(screen.getAllByText('New collection')).toHaveLength(3);
        });

        it('does not expand a collection that has siblings', () => {
            useCollectionStore.setState({
                collections: {
                    c1: node('c1'),
                    c2: node('c2', 'c1'),
                    c4: node('c4'),
                },
                pagers: {
                    [pagerKey('w1')]: pager(['c1', 'c4']),
                    [pagerKey('w1', 'c1')]: pager(['c2']),
                },
            });
            renderPicker({value: undefined});

            expect(visibleCollections()).toEqual(['Col c1', 'Col c4']);
            expect(screen.queryByText('Col c2')).toBeNull();
        });

        it('does not expand a collection whose siblings are not all loaded', () => {
            useCollectionStore.setState({
                collections: {c1: node('c1'), c2: node('c2', 'c1')},
                pagers: {
                    [pagerKey('w1')]: {
                        ...pager(['c1']),
                        next: '/collections?page=2',
                    },
                    [pagerKey('w1', 'c1')]: pager(['c2']),
                },
            });
            renderPicker({value: undefined});

            expect(visibleCollections()).toEqual(['Col c1']);
        });

        it('stays collapsed once the user collapses it', () => {
            useCollectionStore.setState({
                collections: {c1: node('c1'), c2: node('c2', 'c1')},
                pagers: {
                    [pagerKey('w1')]: pager(['c1']),
                    [pagerKey('w1', 'c1')]: pager(['c2']),
                    [pagerKey('w1', 'c2')]: pager([]),
                },
            });
            renderPicker({value: undefined});
            expect(visibleCollections()).toEqual(['Col c1', 'Col c2']);

            act(() => {
                fireEvent.click(screen.getAllByTestId('tree-picker-toggle')[0]);
            });
            expect(visibleCollections()).toEqual(['Col c1']);

            act(() => {
                useCollectionStore.setState(s => ({pagers: {...s.pagers}}));
            });
            expect(visibleCollections()).toEqual(['Col c1']);
        });
    });
});
