'use client';

import {useMemo, useRef, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {toast} from 'sonner';
import {
    ChevronDownIcon,
    ChevronsDownUpIcon,
    ChevronsUpDownIcon,
    EyeIcon,
    EyeOffIcon,
    MoreVerticalIcon,
    PinIcon,
    SearchIcon,
    Settings2Icon,
} from 'lucide-react';
import {AttributeType, Facet, FacetType} from '@/types/api';
import {useResults} from '../ResultProvider';
import {FilterInput} from '@/components/ui/filter-input';
import {Button} from '@alchemy/ui/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@alchemy/ui/ui/menu';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {
    FacetPreference,
    usePreferencesStore,
} from '@/features/preferences/store';
import {ListFacet} from './widgets/ListFacet';
import {BooleanFacet} from './widgets/BooleanFacet';
import {DateHistogramFacet} from './widgets/DateHistogramFacet';
import {GeoDistanceFacet} from './widgets/GeoDistanceFacet';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {FacetSettingsDialog} from './FacetSettingsDialog';
import {
    FacetValueResults,
    FacetValueSearchInput,
    isSearchableFacet,
} from './FacetValueSearch';
import {cn} from '@alchemy/ui/utils/cn';
import {Skeleton} from '@alchemy/ui/ui/misc';
import {ExploreEntityListButton} from '@/features/entities/explore/ExploreEntityListButton';
import {useEntityListsOfFacet} from '@/features/entities/explore/useEntityListsOfFacet';

const EMPTY_FACETS: never[] = [];
export type FacetWidgetProps = {name: string; facet: Facet};

const ORDER_INFINITY = 999999;

export function FacetsPanel() {
    const {t} = useTranslation();
    const {facets, loading} = useResults();
    const prefs =
        usePreferencesStore(s => s.preferences.facets) ?? EMPTY_FACETS;
    const updatePreference = usePreferencesStore(s => s.updatePreference);
    const {openModal} = useModals();
    const [filter, setFilter] = useState('');
    // Per-facet overrides of `defaultCollapsed`, which the expand/collapse all
    // entries set. Toggling one facet must not carry the others along, so
    // those entries reset the overrides instead of shadowing them.
    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const [defaultCollapsed, setDefaultCollapsed] = useState(false);

    // The text searched in the values of each facet whose search is open
    const [searches, setSearches] = useState<
        Record<string, string | undefined>
    >({});
    const searchButtons = useRef<Record<string, HTMLButtonElement | null>>({});

    const setAllCollapsed = (value: boolean) => {
        setDefaultCollapsed(value);
        setCollapsed({});
    };

    const entries = useMemo(() => {
        const list = Object.entries(facets ?? {}).map(([name, facet]) => {
            const pref = prefs.find(p => p.name === name);

            return {
                name,
                facet,
                hidden: !!pref?.hidden,
                pinned: pref && !pref.hidden && pref.order !== undefined,
                order: pref?.order ?? ORDER_INFINITY,
            };
        });
        list.sort(
            (a, b) =>
                a.order - b.order ||
                a.facet.meta.displayName.localeCompare(b.facet.meta.displayName)
        );

        return list;
    }, [facets, prefs]);

    const filtering = filter.trim().length > 0;
    const visible = entries.filter(e => {
        if (!filtering && e.hidden) {
            return false;
        }

        return (
            !filtering ||
            e.facet.meta.displayName
                .toLowerCase()
                .includes(filter.toLowerCase())
        );
    });

    const setFacetPrefs = (
        fn: (prev: FacetPreference[]) => FacetPreference[]
    ) => updatePreference('facets', prev => fn(prev ?? []));

    const hide = (name: string) => {
        const previous = prefs.find(p => p.name === name);
        void setFacetPrefs(prev =>
            prev.some(p => p.name === name)
                ? prev.map(p => (p.name === name ? {...p, hidden: true} : p))
                : [...prev, {name, hidden: true}]
        );
        toast(t('facets.hidden', 'Facet hidden'), {
            action: {
                label: t('common.undo', 'Undo'),
                onClick: () =>
                    setFacetPrefs(prev =>
                        previous
                            ? prev.map(p => (p.name === name ? previous : p))
                            : prev.filter(p => p.name !== name)
                    ),
            },
        });
    };

    const unhide = (name: string) =>
        setFacetPrefs(prev => prev.filter(p => p.name !== name));

    const togglePin = (name: string) =>
        setFacetPrefs(prev => {
            const nextOrder = Math.max(-1, ...prev.map(p => p.order ?? -1)) + 1;
            const existing = prev.find(p => p.name === name);
            if (existing) {
                if (existing.hidden) {
                    return prev.map(p =>
                        p.name === name ? {name, order: nextOrder} : p
                    );
                }

                return prev.filter(p => p.name !== name);
            }

            return [...prev, {name, order: nextOrder}];
        });

    const isOpen = (name: string) => !(collapsed[name] ?? defaultCollapsed);
    const toggleOpen = (name: string) =>
        setCollapsed(prev => ({...prev, [name]: isOpen(name)}));
    const setSearch = (name: string, text: string | undefined) =>
        setSearches(prev => ({...prev, [name]: text}));
    const isSearching = (name: string) =>
        isOpen(name) && searches[name] !== undefined;
    const toggleSearch = (name: string) => {
        if (isSearching(name)) {
            setSearch(name, undefined);
        } else {
            setCollapsed(prev => ({...prev, [name]: false}));
            setSearch(name, searches[name] ?? '');
        }
    };

    if (!facets && loading) {
        return (
            <div className="space-y-3 p-3">
                {[...Array(5)].map((_, i) => (
                    <Skeleton key={i} className="h-8" />
                ))}
            </div>
        );
    }

    return (
        <div className="flex flex-col">
            {/* pt-1: the input focus ring would be clipped by the
                overflowing panel it sits at the very top of. */}
            <div className="flex items-center gap-1 px-2 pt-1 pb-2">
                <FilterInput
                    value={filter}
                    onValueChange={setFilter}
                    aria-label={t('facets.filter', 'Filter the facets')}
                />
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            aria-label={t('common.more', 'More')}
                        >
                            <MoreVerticalIcon />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem
                            onSelect={() => setAllCollapsed(false)}
                        >
                            <ChevronsUpDownIcon />{' '}
                            {t('facets.expand_all', 'Expand all')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => setAllCollapsed(true)}
                        >
                            <ChevronsDownUpIcon />{' '}
                            {t('facets.collapse_all', 'Collapse all')}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() =>
                                openModal(FacetSettingsDialog, {
                                    facets: facets ?? {},
                                })
                            }
                        >
                            <Settings2Icon />{' '}
                            {t('facets.settings', 'Facet settings…')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            {visible.length === 0 ? (
                <p className="px-3 py-4 text-center text-xs text-muted-foreground">
                    {filtering
                        ? t('common.no_match', 'No match')
                        : t('facets.empty', 'No facet for this search')}
                </p>
            ) : null}
            {visible.map(({name, facet, hidden, pinned}) => (
                <div
                    key={name}
                    className="group/facet border-b"
                    data-testid="facet"
                    data-facet={name}
                >
                    <div className="flex items-center pr-1">
                        <button
                            type="button"
                            className={cn(
                                'flex min-w-0 flex-1 items-center gap-1.5 px-3 py-2 text-left text-sm font-medium hover:bg-accent/60',
                                hidden && 'text-destructive'
                            )}
                            aria-expanded={isOpen(name)}
                            onClick={() => toggleOpen(name)}
                        >
                            <ChevronDownIcon
                                className={cn(
                                    'size-4 shrink-0 text-muted-foreground transition-transform',
                                    !isOpen(name) && '-rotate-90'
                                )}
                            />
                            <span className="truncate">
                                {facet.meta.displayName}
                                {facet.meta.locale ? (
                                    <span className="ml-1 text-xs text-muted-foreground">
                                        ({facet.meta.locale})
                                    </span>
                                ) : null}
                            </span>
                        </button>
                        {isSearchableFacet(facet) ? (
                            <Tooltip
                                content={t(
                                    'facets.search_value',
                                    'Search a value'
                                )}
                            >
                                <Button
                                    ref={el => {
                                        searchButtons.current[name] = el;
                                    }}
                                    variant="ghost"
                                    size="icon-xs"
                                    aria-label={t(
                                        'facets.search_value',
                                        'Search a value'
                                    )}
                                    aria-pressed={isSearching(name)}
                                    onClick={() => toggleSearch(name)}
                                    className={cn(
                                        'text-muted-foreground',
                                        isSearching(name) && 'text-primary'
                                    )}
                                >
                                    <SearchIcon />
                                </Button>
                            </Tooltip>
                        ) : null}
                        <span className="flex items-center opacity-0 transition-opacity group-hover/facet:opacity-100 focus-within:opacity-100">
                            <Tooltip
                                content={
                                    pinned
                                        ? t('facets.unpin', 'Unpin')
                                        : t('facets.pin', 'Pin to top')
                                }
                            >
                                <Button
                                    variant="ghost"
                                    size="icon-xs"
                                    onClick={() => togglePin(name)}
                                    className={cn(
                                        pinned && 'text-primary opacity-100'
                                    )}
                                    aria-label={
                                        pinned
                                            ? t('facets.unpin', 'Unpin')
                                            : t('facets.pin', 'Pin to top')
                                    }
                                >
                                    <PinIcon />
                                </Button>
                            </Tooltip>
                            <Tooltip
                                content={
                                    hidden
                                        ? t('facets.show', 'Show facet')
                                        : t('facets.hide', 'Hide facet')
                                }
                            >
                                <Button
                                    variant="ghost"
                                    size="icon-xs"
                                    onClick={() =>
                                        hidden ? unhide(name) : hide(name)
                                    }
                                    aria-label={
                                        hidden
                                            ? t('facets.show', 'Show facet')
                                            : t('facets.hide', 'Hide facet')
                                    }
                                >
                                    {hidden ? <EyeIcon /> : <EyeOffIcon />}
                                </Button>
                            </Tooltip>
                        </span>
                    </div>
                    {isOpen(name) ? (
                        <div className="px-2 pb-2">
                            {searches[name] !== undefined ? (
                                <>
                                    <FacetValueSearchInput
                                        value={searches[name]}
                                        onValueChange={text =>
                                            setSearch(name, text)
                                        }
                                        onClose={() => {
                                            setSearch(name, undefined);
                                            searchButtons.current[
                                                name
                                            ]?.focus();
                                        }}
                                    />
                                    <FacetValueResults
                                        name={name}
                                        facet={facet}
                                        text={searches[name]}
                                    />
                                </>
                            ) : null}
                            {searches[name]?.trim() ? null : (
                                <FacetWidget name={name} facet={facet} />
                            )}
                            {isEntityFacet(facet) ? (
                                <FacetExplore name={name} />
                            ) : null}
                        </div>
                    ) : null}
                </div>
            ))}
        </div>
    );
}

function FacetWidget({name, facet}: FacetWidgetProps) {
    switch (facet.meta.widget) {
        case FacetType.Boolean:
            return <BooleanFacet name={name} facet={facet} />;
        case FacetType.DateRange:
            return <DateHistogramFacet name={name} facet={facet} />;
        case FacetType.GeoDistance:
            return <GeoDistanceFacet name={name} facet={facet} />;
        case FacetType.Entity:
        case FacetType.Text:
        default:
            return <ListFacet name={name} facet={facet} />;
    }
}

function isEntityFacet(facet: Facet): boolean {
    return (
        facet.meta.widget === FacetType.Entity ||
        facet.meta.type === AttributeType.Entity
    );
}

/** The exploration of the entity list(s) behind the facet */
function FacetExplore({name}: {name: string}) {
    const lists = useEntityListsOfFacet(name);

    return lists.length > 0 ? (
        <div className="flex justify-end pt-1">
            <ExploreEntityListButton lists={lists} compact />
        </div>
    ) : null;
}
