import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {act, cleanup, fireEvent, render} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import type {
    Asset,
    AttributeDefinition,
    DisplayProfile,
    ProfileItem,
} from '@/types/api';
import {AttributeType, ProfileItemSection, ProfileItemType} from '@/types/api';
import {useProfileStore} from '@/features/profiles/profileStore';
import {
    AttributeList,
    attributeSectionItems,
    buildAttributeItems,
} from './AttributeList';
import {useAttributeFormatStore} from './formatStore';

vi.mock('./definitionsStore', async importOriginal => ({
    ...(await importOriginal<typeof import('./definitionsStore')>()),
    useDefinitionsById: () => ({}),
}));

function definition(id: string): AttributeDefinition {
    return {
        id,
        slug: id,
        name: id,
        searchSlug: `${id}_text_s`,
        workspace: '/workspaces/ws',
        enabled: true,
        multiple: false,
    } as unknown as AttributeDefinition;
}

const title = definition('title');
const description = definition('description');
const keywords = definition('keywords');

const asset = {
    id: 'a1',
    attributes: [title, description, keywords].map(d => ({
        id: `attr-${d.id}`,
        definition: d,
        value: `${d.id} value`,
        multiple: false,
    })),
} as unknown as Asset;

function pinned(
    definitionId: string,
    section = ProfileItemSection.Attributes
): ProfileItem {
    return {
        id: `item-${definitionId}`,
        section,
        type: ProfileItemType.Definition,
        definition: definitionId,
    } as ProfileItem;
}

function build(
    pinnedItems: ProfileItem[],
    options: {pinnedOnly?: boolean; exclusive?: boolean} = {}
) {
    return buildAttributeItems({
        asset,
        pinnedItems,
        pinnedOnly: options.pinnedOnly ?? false,
        exclusive: options.exclusive,
        definitionsIndex: {},
    }).map(i => i.definition?.id);
}

const all = ['title', 'description', 'keywords'];

describe('buildAttributeItems', () => {
    it('lists every attribute in pinned only mode when nothing is pinned', () => {
        expect(build([], {pinnedOnly: true})).toEqual(all);
    });

    it('lists every attribute when nothing is pinned', () => {
        expect(build([])).toEqual(all);
    });

    it('lists every attribute of an exclusive profile pinning nothing', () => {
        expect(build([], {exclusive: true})).toEqual(all);
        expect(build([], {exclusive: true, pinnedOnly: true})).toEqual(all);
    });

    it('lists only the pinned attributes in pinned only mode', () => {
        expect(build([pinned('keywords')], {pinnedOnly: true})).toEqual([
            'keywords',
        ]);
    });

    it('lists only the pinned attributes of an exclusive profile', () => {
        expect(build([pinned('keywords')], {exclusive: true})).toEqual([
            'keywords',
        ]);
    });

    it('lists the pinned attributes first, then the others', () => {
        expect(build([pinned('keywords')])).toEqual([
            'keywords',
            'title',
            'description',
        ]);
    });

    it('ignores the items pinned to other sections', () => {
        const pinnedItems = attributeSectionItems([
            pinned('keywords', ProfileItemSection.Grid),
        ]);

        expect(pinnedItems).toEqual([]);
        expect(build(pinnedItems, {pinnedOnly: true})).toEqual(all);
    });
});

describe('AttributeList format', () => {
    const i18n = createI18n('en');

    const number = {
        ...definition('number'),
        type: AttributeType.Number,
    } as AttributeDefinition;

    function numberAsset(id: string): Asset {
        return {
            id,
            attributes: [
                {
                    id: `attr-number-${id}`,
                    definition: number,
                    value: 3.14159,
                    multiple: false,
                },
            ],
        } as unknown as Asset;
    }

    function profile(format?: string): DisplayProfile {
        return {
            id: 'p1',
            name: 'Profile',
            capabilities: {edit: false},
            items: [
                {
                    id: 'item-number',
                    section: ProfileItemSection.Attributes,
                    type: ProfileItemType.Definition,
                    definition: number.id,
                    format,
                },
            ],
        } as unknown as DisplayProfile;
    }

    function view(asset: Asset) {
        return (
            <I18nextProvider i18n={i18n}>
                <TooltipPrimitive.Provider>
                    <AttributeList asset={asset} controls />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        );
    }

    const displayed = () => document.querySelector('dd')?.textContent;

    function clickEye() {
        const eye = document.querySelector('.lucide-eye')?.closest('button');
        expect(eye).toBeTruthy();
        fireEvent.click(eye!);
    }

    beforeEach(() => {
        useAttributeFormatStore.setState({
            byType: {},
            byDefinition: {},
            profileOverrides: {},
        });
    });

    afterEach(() => {
        cleanup();
        useProfileStore.setState({current: undefined});
    });

    it('changes the format imposed by the profile temporarily', () => {
        useProfileStore.setState({current: profile('fixed')});
        render(view(numberAsset('a1')));
        expect(displayed()).toBe('3.14');

        clickEye();
        expect(displayed()).toBe('3.14e+0');
        expect(useAttributeFormatStore.getState().byDefinition).toEqual({});

        clickEye();
        expect(displayed()).toBe('3.14159');
    });

    it('keeps the temporary format on another asset', () => {
        useProfileStore.setState({current: profile('fixed')});
        const {rerender, unmount} = render(view(numberAsset('a1')));
        clickEye();
        expect(displayed()).toBe('3.14e+0');

        rerender(view(numberAsset('a2')));
        expect(displayed()).toBe('3.14e+0');

        unmount();
        render(view(numberAsset('a3')));
        expect(displayed()).toBe('3.14e+0');
    });

    it('follows a change of the profile format', () => {
        useProfileStore.setState({current: profile('fixed')});
        render(view(numberAsset('a1')));
        clickEye();
        expect(displayed()).toBe('3.14e+0');

        act(() => useProfileStore.setState({current: profile('integer')}));
        expect(displayed()).toBe('3');
    });

    it('keeps the session choice without a format in the profile', () => {
        useProfileStore.setState({current: profile()});
        const {rerender} = render(view(numberAsset('a1')));
        expect(displayed()).toBe('3.14159');

        clickEye();
        expect(displayed()).toBe('3');
        expect(useAttributeFormatStore.getState().byDefinition).toEqual({
            [number.id]: 'integer',
        });

        rerender(view(numberAsset('a2')));
        expect(displayed()).toBe('3');
    });
});
