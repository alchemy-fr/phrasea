'use client';

import {
    ClipboardEvent,
    FormEvent,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import {useTranslation} from 'react-i18next';
import {LocateFixedIcon, SearchIcon, XIcon} from 'lucide-react';
import {useSearch} from './SearchProvider';
import {
    BuiltInAttribute,
    VISUAL_PHRASE_MAX_LENGTH,
    visualCondition,
} from './searchState';
import {useDefinitionsStore} from '@/features/attributes/definitionsStore';
import {useResults} from './ResultProvider';
import {Button} from '@alchemy/ui/ui/button';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {cn} from '@alchemy/ui/utils/cn';
import {SearchMoreMenu} from './SearchMoreMenu';
import {SortByButton} from './sort/SortByButton';
import type {SearchSuggestion} from '@/types/api';
import {useBrowserLocation} from '@/hooks/useBrowserLocation';
import {
    HierarchyLevel,
    useSearchSuggestions,
} from './suggest/useSearchSuggestions';
import {
    findConditionId,
    findExactValue,
    parseSearchInput,
    RawSuggestion,
    SuggestionItem,
    ValueSuggestion,
} from './suggest/filterSuggestions';
import type {AttributeEntity} from '@/types/api';
import {entityLabel} from '@/features/attributes/types/registry';
import {isUuid, resolveEntityId} from './resolvePastedId';
import {useAssetOpener} from '@/features/assets/useAssetOpener';
import {useAssetStore} from '@/features/assets/assetStore';
import {useAuth} from '@/lib/auth/AuthProvider';
import {useRecentSearches} from './recent/useRecentSearches';
import {usePopularTerms} from './suggest/usePopularTerms';
import {
    menuColumns,
    menuItemFilters,
    menuItemKey,
    SearchMenu,
    SearchMenuItem,
} from './SearchMenu';

export function SearchBar() {
    const {t} = useTranslation();
    const search = useSearch();
    const {loading, facets} = useResults();
    const [value, setValue] = useState(search.query);
    const [focused, setFocused] = useState(false);
    // The highlighted item, by key: the items loaded later move the others
    const [activeKey, setActiveKey] = useState<string>();
    // The highlighted attribute of this item, -1 for the item itself
    const [activeFilter, setActiveFilter] = useState(-1);
    const inputRef = useRef<HTMLInputElement>(null);
    const {requestLocation, loading: locating} = useBrowserLocation();
    const openAsset = useAssetOpener();
    const valueRef = useRef(value);
    const idResolution = useRef(0);
    const {isAuthenticated} = useAuth();
    const menuId = useId();
    // The input is focused on mount (autoFocus): only a focus of the user
    // opens the menu
    const mounted = useRef(false);
    const [menuUsed, setMenuUsed] = useState(false);
    if (focused && !menuUsed) {
        setMenuUsed(true);
    }

    useEffect(() => {
        mounted.current = true;
    }, []);

    useEffect(() => {
        valueRef.current = value;
    }, [value]);

    useEffect(() => {
        setValue(search.query);
        search.setInputQuery(search.query);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search.query]);

    // The levels opened in the hierarchy of the field being typed
    const [browse, setBrowse] = useState<{
        field: string;
        levels: HierarchyLevel[];
    }>();
    const parsed = parseSearchInput(value);
    const field = parsed.mode === 'field' ? parsed.field : undefined;
    const levels =
        field !== undefined && browse?.field === field ? browse.levels : [];

    const {mode, hierarchy, items, valuePrefix} = useSearchSuggestions(value, {
        enabled: focused,
        facets,
        levels,
    });
    const clearHighlight = () => {
        setActiveKey(undefined);
        setActiveFilter(-1);
    };
    const closeMenu = () => {
        setFocused(false);
        setActiveFilter(-1);
    };
    const openLevel = (entity: AttributeEntity) => {
        if (field === undefined) {
            return;
        }
        setBrowse({
            field,
            levels: [...levels, {id: entity.id, label: entityLabel(entity)}],
        });
        clearHighlight();
        inputRef.current?.focus();
    };
    const goUp = () => {
        if (field !== undefined) {
            setBrowse({field, levels: levels.slice(0, -1)});
        }
        clearHighlight();
        inputRef.current?.focus();
    };
    const recent = useRecentSearches({
        enabled: menuUsed && isAuthenticated,
        filter: value,
    });
    const emptyInput = value.trim() === '';
    const popular = usePopularTerms({enabled: menuUsed && emptyInput});

    // The API only lists it when the images can be searched
    const hasVisual = useDefinitionsStore(s =>
        s.builtIn.some(d => d.slug === BuiltInAttribute.Visual)
    );
    const phrase = value.trim();
    const visualPhrase =
        hasVisual &&
        mode === 'text' &&
        phrase.length <= VISUAL_PHRASE_MAX_LENGTH &&
        !isUuid(phrase)
            ? phrase
            : '';

    // One list in display order (left column first) for the keyboard
    const menuItems = useMemo((): SearchMenuItem[] => {
        if (!focused) {
            return [];
        }
        const suggestionItems = items.map((item): SearchMenuItem => ({
            kind: 'suggestion',
            item,
        }));
        // A `field:` being typed: its values only
        if (mode === 'field') {
            return suggestionItems;
        }

        return [
            ...(emptyInput
                ? popular.map((group): SearchMenuItem => ({
                      kind: 'popular',
                      ...group,
                  }))
                : suggestionItems),
            ...(visualPhrase
                ? [{kind: 'visual', phrase: visualPhrase} as const]
                : []),
            ...recent.items.map((search): SearchMenuItem => ({
                kind: 'recent',
                search,
            })),
        ];
    }, [focused, mode, items, recent.items, emptyInput, popular, visualPhrase]);
    const showMenu = menuItems.length > 0;
    const columns = useMemo(() => menuColumns(menuItems), [menuItems]);
    // -1 as well once the highlighted item is gone (suggestions answering
    // after the arrow keys moved on the previous ones)
    const selectedIndex =
        activeKey === undefined
            ? -1
            : menuItems.findIndex(item => menuItemKey(item) === activeKey);
    const selectedFilters =
        selectedIndex >= 0 ? menuItemFilters(menuItems[selectedIndex]) : [];
    const highlight = (index: number) => {
        setActiveKey(menuItemKey(menuItems[index]));
        setActiveFilter(-1);
    };
    const optionId = (index: number) => `${menuId}-option-${index}`;

    const setInput = (next: string) => {
        setValue(next);
        search.setInputQuery(next);
        clearHighlight();
    };

    /**
     * Opens the asset, or filters on the collection / workspace, a bare UUID
     * belongs to. The result is dropped when the input changed meanwhile, or
     * when a later resolution started.
     */
    const applyId = async (id: string, fallbackQuery?: string) => {
        const request = ++idResolution.current;
        const resolved = await resolveEntityId(id);
        if (
            request !== idResolution.current ||
            valueRef.current.trim() !== id
        ) {
            return;
        }

        switch (resolved?.type) {
            case 'asset':
                setInput(search.query);
                useAssetStore.getState().setAssets([resolved.asset]);
                openAsset(resolved.asset, {siblings: [resolved.asset.id]});
                break;
            case 'collection':
                setInput('');
                search.selectCollection(
                    resolved.collection.id,
                    resolved.collection
                );
                break;
            case 'workspace':
                setInput('');
                search.selectWorkspace(
                    resolved.workspace.id,
                    resolved.workspace
                );
                break;
            default:
                if (fallbackQuery === undefined) {
                    return;
                }
                search.setQuery(fallbackQuery);
        }
        closeMenu();
    };

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        if (isUuid(value)) {
            applyId(value.trim(), value);
        } else {
            search.setQuery(value);
        }
        closeMenu();
        inputRef.current?.blur();
    };

    const onPaste = (e: ClipboardEvent<HTMLInputElement>) => {
        const input = e.currentTarget;
        const start = input.selectionStart ?? value.length;
        const end = input.selectionEnd ?? start;
        const next =
            value.slice(0, start) +
            e.clipboardData.getData('text') +
            value.slice(end);
        // The paste itself goes on: the input shows the UUID until resolved
        if (isUuid(next)) {
            applyId(next.trim());
        }
    };

    const applyTextSuggestion = (s: SearchSuggestion) => {
        if (s.t === 'collection' && s.tId) {
            setInput('');
            search.selectCollection(s.tId);
        } else if (s.t === 'workspace' && s.tId) {
            setInput('');
            search.selectWorkspace(s.tId);
        } else {
            const q = `"${s.name}"`;
            setInput(q);
            search.setQuery(q);
        }
        closeMenu();
    };

    const applyMenuItem = (item: SearchMenuItem) => {
        switch (item.kind) {
            case 'recent':
                setInput(item.search.data.query ?? '');
                search.restoreSearch(item.search.data);
                closeMenu();
                break;
            case 'popular':
                applyTextSuggestion(item.suggestion);
                break;
            case 'suggestion':
                applyItem(item.item);
                break;
            case 'visual':
                search.upsertCondition({
                    ...visualCondition(item.phrase),
                    resetQuery: true,
                    resetSort: true,
                });
                setInput('');
                closeMenu();
                break;
        }
    };

    /** Adds the condition to the search */
    const applyFilter = (filter: ValueSuggestion | RawSuggestion) => {
        setBrowse(undefined);
        search.upsertCondition({
            id: findConditionId(search.conditions, filter.definition),
            query: filter.query,
            resetQuery: true,
            ...(filter.definition.slug === BuiltInAttribute.Visual
                ? {resetSort: true}
                : {}),
        });
        setInput('');
        inputRef.current?.focus();
    };

    /** Filters on an attribute of a suggested term, which picks it as well */
    const applyAttributeFilter = (filter: ValueSuggestion) => {
        applyFilter(filter);
        closeMenu();
    };

    const applyItem = (item: SuggestionItem) => {
        switch (item.kind) {
            case 'text':
                applyTextSuggestion(item.suggestion);
                break;
            case 'field':
                // Go on with the values of the field
                setInput(item.text);
                inputRef.current?.focus();
                break;
            case 'up':
                goUp();
                break;
            case 'value':
            case 'raw':
                if (
                    item.kind === 'value' &&
                    item.hierarchy &&
                    !item.hierarchy.selectable
                ) {
                    openLevel(item.hierarchy.entity);
                    break;
                }
                applyFilter(item);
                break;
        }
    };

    const sameAsCurrent = value === search.query;

    return (
        <form
            onSubmit={submit}
            className="flex items-center gap-2"
            role="search"
        >
            <div className="relative min-w-0 flex-1">
                <SearchIcon className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    ref={inputRef}
                    type="search"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded={showMenu}
                    aria-controls={showMenu ? menuId : undefined}
                    aria-activedescendant={
                        showMenu && selectedIndex >= 0
                            ? optionId(selectedIndex)
                            : undefined
                    }
                    data-testid="search-input"
                    aria-label={t('search.label', 'Search assets')}
                    value={value}
                    autoFocus
                    placeholder={t('search.placeholder', 'Search assets…')}
                    className="h-10 w-full rounded-lg border bg-card pr-9 pl-9 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring/60 [&::-webkit-search-cancel-button]:hidden"
                    onChange={e => {
                        setInput(e.target.value);
                        setFocused(true);
                    }}
                    onPaste={onPaste}
                    onFocus={() => {
                        if (mounted.current) {
                            setFocused(true);
                        }
                    }}
                    onClick={() => setFocused(true)}
                    onBlur={() => setTimeout(() => closeMenu(), 150)}
                    onKeyDown={e => {
                        const modified = e.ctrlKey || e.metaKey || e.altKey;
                        // Ctrl+A must select the text, not the asset list
                        if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
                            e.stopPropagation();
                        }
                        if (e.key === 'Enter') {
                            if (showMenu && selectedIndex >= 0) {
                                e.preventDefault();
                                const filter = selectedFilters[activeFilter];
                                if (filter) {
                                    applyAttributeFilter(filter);
                                } else {
                                    applyMenuItem(menuItems[selectedIndex]);
                                }
                            } else if (mode === 'field') {
                                // A `field:` input is a filter being typed,
                                // never a text search: apply the typed value,
                                // else the suggested value equal to it, else
                                // the only value left by the typed prefix
                                e.preventDefault();
                                const item =
                                    items.find(i => i.kind === 'raw') ??
                                    findExactValue(
                                        items.filter(
                                            (i): i is ValueSuggestion =>
                                                i.kind === 'value'
                                        ),
                                        valuePrefix
                                    );
                                if (item) {
                                    applyItem(item);
                                } else if (valuePrefix && items.length === 1) {
                                    applyItem(items[0]);
                                }
                            }

                            return;
                        }
                        if (!showMenu) {
                            if (e.key === 'ArrowDown') {
                                setFocused(true);
                            }

                            return;
                        }
                        if (hierarchy) {
                            // Right: opens the level of the highlighted value;
                            // left, before any value typed: the upper level
                            const active = items[selectedIndex];
                            if (
                                e.key === 'ArrowRight' &&
                                active?.kind === 'value' &&
                                active.hierarchy?.canOpen
                            ) {
                                e.preventDefault();
                                openLevel(active.hierarchy.entity);

                                return;
                            }
                            if (
                                e.key === 'ArrowLeft' &&
                                !valuePrefix &&
                                levels.length > 0
                            ) {
                                e.preventDefault();
                                goUp();

                                return;
                            }
                        }
                        const columnIndex = columns.findIndex(c =>
                            c.indexes.includes(selectedIndex)
                        );
                        const {indexes} = columns[Math.max(0, columnIndex)];
                        // -1 without a highlighted item, as `columnIndex`
                        const rank = indexes.indexOf(selectedIndex);
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            highlight(
                                indexes[Math.min(indexes.length - 1, rank + 1)]
                            );
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            if (rank > 0) {
                                highlight(indexes[rank - 1]);
                            } else {
                                clearHighlight();
                            }
                        } else if (
                            (e.key === 'ArrowLeft' || e.key === 'ArrowRight') &&
                            !modified &&
                            !e.shiftKey
                        ) {
                            // The cursor of the input moves as long as no item
                            // is highlighted
                            if (rank < 0 || columns.length < 2) {
                                return;
                            }
                            e.preventDefault();
                            const next =
                                columns[
                                    columnIndex +
                                        (e.key === 'ArrowRight' ? 1 : -1)
                                ];
                            if (next) {
                                highlight(
                                    next.indexes[
                                        Math.min(next.indexes.length - 1, rank)
                                    ]
                                );
                            }
                        } else if (e.key === 'Tab' && !modified) {
                            // Past the attributes of the item, the focus leaves
                            // the input
                            const next = activeFilter + (e.shiftKey ? -1 : 1);
                            if (next >= -1 && next < selectedFilters.length) {
                                e.preventDefault();
                                setActiveFilter(next);
                            }
                        } else if (e.key === 'Escape') {
                            closeMenu();
                        }
                    }}
                />
                {value ? (
                    <button
                        type="button"
                        className="absolute top-1/2 right-2 -translate-y-1/2 rounded-full p-1 text-muted-foreground hover:bg-accent hover:text-foreground"
                        aria-label={t('search.clear', 'Clear')}
                        data-testid="search-clear"
                        onClick={() => {
                            setValue('');
                            search.setQuery('');
                            inputRef.current?.focus();
                        }}
                    >
                        <XIcon className="size-4" />
                    </button>
                ) : null}

                {showMenu ? (
                    <SearchMenu
                        id={menuId}
                        items={menuItems}
                        activeIndex={selectedIndex}
                        activeFilter={activeFilter}
                        optionId={optionId}
                        onHover={highlight}
                        onSelect={applyMenuItem}
                        onFilter={applyAttributeFilter}
                        onOpen={openLevel}
                        onRemoveRecent={item => {
                            clearHighlight();
                            recent.remove(item.id);
                        }}
                        onClearRecent={() => {
                            clearHighlight();
                            recent.clear();
                        }}
                    />
                ) : null}
            </div>

            <Tooltip
                content={
                    search.geolocation
                        ? t('search.geo.disable', 'Disable "around me"')
                        : t('search.geo.enable', 'Search around me')
                }
            >
                <Button
                    type="button"
                    variant={search.geolocation ? 'secondary' : 'ghost'}
                    size="icon"
                    loading={locating}
                    onClick={async () => {
                        if (search.geolocation) {
                            search.setGeolocation(undefined);

                            return;
                        }
                        const pos = await requestLocation();
                        if (pos) {
                            search.setGeolocation(`${pos.lat},${pos.lng}`);
                        }
                    }}
                    aria-label={t('search.geo.enable', 'Search around me')}
                    data-testid="search-geo"
                >
                    <LocateFixedIcon
                        className={cn(search.geolocation && 'text-primary')}
                    />
                </Button>
            </Tooltip>
            <SortByButton />
            <Button
                type="submit"
                data-testid="search-submit"
                disabled={sameAsCurrent && loading}
                className="hidden sm:inline-flex"
            >
                {t('search.submit', 'Search')}
            </Button>
            <SearchMoreMenu />
        </form>
    );
}
