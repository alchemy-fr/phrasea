import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {AttributeType, type Facet, type FacetBucket} from '@/types/api';
import {ListFacet} from './ListFacet';

const condition = vi.hoisted(() => ({
    selected: [] as string[],
    toggleValue: vi.fn(),
}));

vi.mock('../useFacetCondition', () => ({
    useFacetCondition: () => ({
        active: false,
        builder: {includeMissing: false},
        hasValue: (v: string) => condition.selected.includes(v),
        toggleValue: condition.toggleValue,
        toggleMissing: vi.fn(),
    }),
}));

function collection(
    id: string,
    label: string,
    parentId: string | null
): FacetBucket {
    return {
        key: {
            value: id,
            label,
            item: {id, name: label.split(' / ').pop(), parentId},
        },
        doc_count: 1,
    };
}

const facet = (buckets: FacetBucket[]): Facet => ({
    meta: {
        displayName: 'Collections',
        sortable: true,
        type: AttributeType.CollectionPath,
    },
    buckets,
});

const i18n = createI18n('en');
const ui = (buckets: FacetBucket[]) => (
    <I18nextProvider i18n={i18n}>
        <ListFacet name="@collection" facet={facet(buckets)} />
    </I18nextProvider>
);

const rows = () => screen.getAllByTestId('facet-value');
const labels = () =>
    rows().map(r => r.querySelector('span.truncate')!.textContent);

const archives = [
    collection('archives', 'Archives', null),
    collection('y2019', 'Archives / 2019', 'archives'),
    collection('y2020', 'Archives / 2020', 'archives'),
];
const others = [
    collection('orphan', 'Hidden / Orphan', 'unlisted'),
    collection('press', 'Press', null),
];

describe('ListFacet', () => {
    beforeEach(() => {
        condition.selected = [];
        condition.toggleValue.mockReset();
    });

    it('nests the collections, named without the path of their parent', () => {
        render(ui([...archives, ...others]));

        expect(labels()).toEqual(['Archives', 'Hidden / Orphan', 'Press']);

        fireEvent.click(
            screen.getAllByRole('button', {name: /^Content of/})[0]
        );
        expect(labels()).toEqual([
            'Archives',
            '2019',
            '2020',
            'Hidden / Orphan',
            'Press',
        ]);
        expect(rows()[1].title).toBe('Archives / 2019');
    });

    it('selects a collection by its ID, with its descendants', () => {
        condition.selected = ['archives'];
        render(ui([...archives, ...others]));
        fireEvent.click(
            screen.getAllByRole('button', {name: /^Content of/})[0]
        );

        expect(rows().map(r => r.dataset.selected)).toEqual([
            'true',
            'true',
            'true',
            undefined,
            undefined,
        ]);

        fireEvent.click(screen.getByRole('checkbox', {name: /Press/}));
        expect(condition.toggleValue).toHaveBeenCalledWith('press');
    });

    it('keeps closed a branch the user has closed', () => {
        const {rerender} = render(ui(archives));
        expect(labels()).toEqual(['Archives', '2019', '2020']);

        fireEvent.click(
            screen.getAllByRole('button', {name: /^Content of/})[0]
        );
        expect(labels()).toEqual(['Archives']);

        rerender(ui([archives[0], archives[1]]));
        expect(labels()).toEqual(['Archives']);
    });

    it('opens a branch once it holds a selected value, unless the user closed it', () => {
        const {rerender} = render(ui([...archives, ...others]));
        condition.selected = ['y2020'];
        rerender(ui([...archives, ...others]));
        expect(labels()).toContain('2020');

        condition.selected = [];
        const toggle = () =>
            screen.getAllByRole('button', {name: /^Content of/})[0];
        fireEvent.click(toggle());
        condition.selected = ['y2019'];
        rerender(ui([...archives, ...others]));
        expect(labels()).not.toContain('2019');
    });
});
