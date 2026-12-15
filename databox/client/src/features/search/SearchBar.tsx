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
import {SearchMenu, SearchMenuItem} from './SearchMenu';

export function SearchBar() {
    const {t} = useTranslation();
    const search = useSearch();
    const {loading, facets} = useResults();
    const [value, setValue] = useState(search.query);
    const [focused, setFocused] = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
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
    const openLevel = (entity: AttributeEntity) => {
        if (field === undefined) {
            return;
        }
        setBrowse({
            field,
            levels: [...levels, {id: entity.id, label: entityLabel(entity)}],
        });
        setActiveIndex(-1);
        inputRef.current?.focus();
    };
    const goUp = () => {
        if (field !== undefined) {
            setBrowse({field, levels: levels.slice(0, -1)});
        }
        setActiveIndex(-1);
        inputRef.current?.focus();
    };
    const recent = useRecentSearches({
        enabled: menuUsed && isAuthenticated,
        filter: value,
    });
    const emptyInput = value.trim() === '';
    const popular = usePopularTerms({enabled: menuUsed && emptyInput});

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
            ...recent.items.map((search): SearchMenuItem => ({
                kind: 'recent',
                search,
            })),
            ...(emptyInput
                ? popular.map((suggestion): SearchMenuItem => ({
                      kind: 'popular',
                      suggestion,
                  }))
                : suggestionItems),
        ];
    }, [focused, mode, items, recent.items, emptyInput, popular]);
    const showMenu = menuItems.length > 0;
    // The list can shrink under the highlighted item (suggestions answering
    // after the arrow keys moved on the previous ones)
    const selectedIndex = activeIndex < menuItems.length ? activeIndex : -1;
    const optionId = (index: number) => `${menuId}-option-${index}`;

    const setInput = (next: string) => {
        setValue(next);
        search.setInputQuery(next);
        setActiveIndex(-1);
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
        setFocused(false);
    };

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        if (isUuid(value)) {
            applyId(value.trim(), value);
        } else {
            search.setQuery(value);
        }
        setFocused(false);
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
        setFocused(false);
    };

    const applyMenuItem = (item: SearchMenuItem) => {
        switch (item.kind) {
            case 'recent':
                setInput(item.search.data.query ?? '');
                search.restoreSearch(item.search.data);
                setFocused(false);
                break;
            case 'popular':
                applyTextSuggestion(item.suggestion);
                break;
            case 'suggestion':
                applyItem(item.item);
                break;
        }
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
                setBrowse(undefined);
                search.upsertCondition({
                    id: findConditionId(search.conditions, item.definition),
                    query: item.query,
                    resetQuery: true,
                });
                setInput('');
                inputRef.current?.focus();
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
            <div className="relative flex-1">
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
                    onBlur={() => setTimeout(() => setFocused(false), 150)}
                    onKeyDown={e => {
                        // Ctrl+A must select the text, not the asset list
                        if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
                            e.stopPropagation();
                        }
                        if (e.key === 'Enter') {
                            if (showMenu && selectedIndex >= 0) {
                                e.preventDefault();
                                applyMenuItem(menuItems[selectedIndex]);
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
                            const active = items[activeIndex];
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
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            setActiveIndex(
                                Math.min(
                                    menuItems.length - 1,
                                    selectedIndex + 1
                                )
                            );
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            setActiveIndex(Math.max(-1, selectedIndex - 1));
                        } else if (e.key === 'Escape') {
                            setFocused(false);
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
                        optionId={optionId}
                        onHover={setActiveIndex}
                        onSelect={applyMenuItem}
                        onOpen={openLevel}
                        onRemoveRecent={item => {
                            setActiveIndex(-1);
                            recent.remove(item.id);
                        }}
                        onClearRecent={() => {
                            setActiveIndex(-1);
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
