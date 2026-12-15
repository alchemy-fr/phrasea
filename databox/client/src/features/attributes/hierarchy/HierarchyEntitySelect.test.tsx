import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {createI18n} from '@/i18n';
import type {AttributeEntity} from '@/types/api';
import {HierarchyEntitySelect} from './HierarchyEntitySelect';

const api = vi.hoisted(() => ({
    getAttributeEntities: vi.fn(),
    loadAttributeEntity: vi.fn(),
    postAttributeEntity: vi.fn(),
}));
vi.mock('@/lib/api/metadata', () => api);
vi.mock('@/components/form/selects', () => ({
    entityOption: (e: AttributeEntity) => ({
        value: e.id,
        label: e.value,
        render: <span>{`${e.value} (in ${e.parentId ?? '-'})`}</span>,
    }),
}));

globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof ResizeObserver;
globalThis.IntersectionObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
} as unknown as typeof IntersectionObserver;
Element.prototype.scrollIntoView ??= () => {};

const entity = (
    id: string,
    depth: number,
    childCount = 0,
    parentId: string | null = null
) =>
    ({
        id,
        value: id,
        translations: {},
        hierarchyDepth: depth,
        childCount,
        parentId,
    }) as unknown as AttributeEntity;

/**
 *   animal (0)
 *   ├─ mammal (1) ─ dog (2)
 *   └─ bird (1)
 *   plant (0)
 */
const levels: Record<string, AttributeEntity[]> = {
    root: [entity('animal', 0, 2), entity('plant', 0)],
    animal: [entity('mammal', 1, 1, 'animal'), entity('bird', 1, 0, 'animal')],
    mammal: [entity('dog', 2, 0, 'mammal')],
};

function renderSelect(
    depthMin: number | null = 1,
    value?: string,
    depthMax: number | null = null,
    allowNewValues?: boolean
) {
    const onChange = vi.fn();
    render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <HierarchyEntitySelect
                    listId="l1"
                    definitionId="d1"
                    depthMin={depthMin}
                    depthMax={depthMax}
                    allowNewValues={allowNewValues}
                    value={value}
                    onChange={onChange}
                />
            </I18nextProvider>
        </QueryClientProvider>
    );
    fireEvent.click(screen.getByRole('combobox'));

    return onChange;
}

const option = (name: string) => screen.getByRole('option', {name});

describe('HierarchyEntitySelect', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.getAttributeEntities.mockImplementation(
            async (o: {parent?: string; query?: string}) => ({
                items: o.query
                    ? [
                          entity('mammal', 1, 1, 'animal'),
                          entity('dog', 2, 0, 'mammal'),
                      ]
                    : levels[o.parent ?? 'root'],
                total: 2,
            })
        );
    });

    it('browses the hierarchy level by level, as a flat list', async () => {
        const onChange = renderSelect();

        await screen.findByText('plant');
        expect(api.getAttributeEntities).toHaveBeenCalledWith({
            list: 'l1',
            depth: 0,
            order: {position: 'asc', value: 'asc'},
            url: undefined,
        });

        // Above the accepted depths: greyed out, a click does nothing
        expect(screen.getByText('animal').className).toContain('opacity-50');
        fireEvent.click(screen.getByText('animal'));
        expect(screen.queryByText('bird')).toBeNull();
        expect(screen.getByText('plant')).toBeTruthy();

        // Only its arrow opens its level
        fireEvent.click(
            screen.getByRole('button', {name: 'Show the values under animal'})
        );
        await screen.findByText('bird');
        expect(screen.queryByText('plant')).toBeNull();
        expect(screen.getByTestId('hierarchy-level').textContent).toBe(
            'animal'
        );
        expect(onChange).not.toHaveBeenCalled();

        // A selectable entity with children: its arrow opens its level
        fireEvent.click(
            screen.getByRole('button', {name: 'Show the values under mammal'})
        );
        await screen.findByText('dog');
        expect(screen.getByTestId('hierarchy-level').textContent).toBe(
            'animal / mammal'
        );

        fireEvent.click(screen.getByRole('button', {name: 'Upper level'}));
        await screen.findByText('bird');
        fireEvent.click(screen.getByText('bird'));
        expect(onChange).toHaveBeenCalledWith(
            'bird',
            expect.objectContaining({id: 'bird'})
        );
    });

    it('browses below the deepest accepted level, greyed out', async () => {
        const onChange = renderSelect(null, undefined, 0);
        await screen.findByText('plant');
        expect(screen.getByText('animal').className).not.toContain(
            'opacity-50'
        );

        fireEvent.click(
            screen.getByRole('button', {name: 'Show the values under animal'})
        );
        await screen.findByText('bird');
        expect(screen.getByText('bird').className).toContain('opacity-50');
        fireEvent.click(screen.getByText('bird'));
        expect(onChange).not.toHaveBeenCalled();

        // The keyboard: right opens the highlighted value, left goes up
        const input = screen.getByPlaceholderText('Search…');
        fireEvent.keyDown(input, {key: 'ArrowUp'});
        await waitFor(() =>
            expect(option('mammal').getAttribute('data-selected')).toBe('true')
        );
        fireEvent.keyDown(input, {key: 'ArrowRight'});
        await screen.findByText('dog');
        expect(screen.getByTestId('hierarchy-level').textContent).toBe(
            'animal / mammal'
        );
        fireEvent.keyDown(input, {key: 'ArrowLeft'});
        await screen.findByText('bird');
        fireEvent.keyDown(input, {key: 'Enter'});
        expect(onChange).not.toHaveBeenCalled();
    });

    it('opens on the level of the value', async () => {
        const byId: Record<string, AttributeEntity> = {
            dog: {
                ...entity('dog', 2, 0, 'mammal'),
                ancestorIds: ['mammal', 'animal'],
            },
            mammal: entity('mammal', 1, 1, 'animal'),
            animal: entity('animal', 0, 2),
        };
        api.loadAttributeEntity.mockImplementation(
            async (id: string) => byId[id]
        );
        renderSelect(1, 'dog');

        await screen.findByRole('option', {name: 'dog'});
        expect(screen.getByTestId('hierarchy-level').textContent).toBe(
            'animal / mammal'
        );
        expect(api.getAttributeEntities).toHaveBeenCalledTimes(1);
        expect(api.getAttributeEntities).toHaveBeenCalledWith(
            expect.objectContaining({parent: 'mammal'})
        );
        expect(screen.getByRole('option', {selected: true}).textContent).toBe(
            'dog'
        );

        // Browsed elsewhere, then opened again: back on the value
        fireEvent.click(screen.getByRole('button', {name: 'Upper level'}));
        await screen.findByText('bird');
        fireEvent.keyDown(screen.getByPlaceholderText('Search…'), {
            key: 'Escape',
        });
        await waitFor(() => expect(screen.queryByText('bird')).toBeNull());
        fireEvent.click(screen.getByRole('combobox'));
        await screen.findByRole('option', {name: 'dog'});
        expect(screen.getByTestId('hierarchy-level').textContent).toBe(
            'animal / mammal'
        );
    });

    it('lists all the matches of a search in the order of the hierarchy', async () => {
        const onChange = renderSelect();
        await screen.findByText('plant');

        fireEvent.change(screen.getByPlaceholderText('Search…'), {
            target: {value: 'm'},
        });
        await screen.findByText('dog (in mammal)');
        await waitFor(() =>
            expect(api.getAttributeEntities).toHaveBeenCalledWith({
                list: 'l1',
                definition: 'd1',
                query: 'm',
                order: {hierarchy: 'asc'},
                url: undefined,
            })
        );
        expect(screen.getAllByRole('option').map(o => o.textContent)).toEqual([
            'mammal (in animal)',
            'dog (in mammal)',
        ]);
        // No browsing among the matches
        expect(screen.queryByRole('button', {name: 'Upper level'})).toBeNull();
        expect(
            screen.queryByRole('button', {name: /Show the values under/})
        ).toBeNull();

        fireEvent.click(screen.getByText('mammal (in animal)'));
        expect(onChange).toHaveBeenCalledWith(
            'mammal',
            expect.objectContaining({id: 'mammal'})
        );
    });

    it('adds a typed value under the level being browsed', async () => {
        api.postAttributeEntity.mockImplementation(
            async (_listId: string, data: {value: string; parent?: string}) => {
                const parentId = data.parent?.split('/').pop() ?? null;

                return entity(data.value, parentId ? 1 : 0, 0, parentId);
            }
        );
        const onChange = renderSelect(null, undefined, null, true);
        await screen.findByText('plant');
        const input = screen.getByPlaceholderText('Search…');

        // A homonym of another level does not prevent it
        fireEvent.change(input, {target: {value: 'Dog'}});
        await screen.findByText('dog (in mammal)');
        expect(screen.getByText('Add "Dog" to the top level')).toBeTruthy();

        fireEvent.change(input, {target: {value: ''}});
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Show the values under animal',
            })
        );
        await screen.findByText('bird');

        // A value of the level: nothing to add
        fireEvent.change(input, {target: {value: 'Mammal'}});
        await screen.findByText('mammal (in animal)');
        expect(screen.queryByTestId('hierarchy-add-free-value')).toBeNull();

        fireEvent.change(input, {target: {value: ' Atlantis '}});
        fireEvent.click(await screen.findByText('Add "Atlantis" under animal'));
        await waitFor(() =>
            expect(onChange).toHaveBeenCalledWith(
                'Atlantis',
                expect.objectContaining({parentId: 'animal'})
            )
        );
        expect(api.postAttributeEntity).toHaveBeenCalledWith(
            'l1',
            {
                value: 'Atlantis',
                parent: '/attribute-entities/animal',
            },
            {reuse: true}
        );
    });

    it('adds no value at a level the field does not accept', async () => {
        renderSelect(1, undefined, 1, true);
        await screen.findByText('plant');
        const input = screen.getByPlaceholderText('Search…');

        // The top level is above the accepted depth
        fireEvent.change(input, {target: {value: 'Atlantis'}});
        await screen.findByText('dog (in mammal)');
        expect(screen.queryByTestId('hierarchy-add-free-value')).toBeNull();

        // Below the deepest accepted level
        fireEvent.change(input, {target: {value: ''}});
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Show the values under animal',
            })
        );
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Show the values under mammal',
            })
        );
        await screen.findByText('dog');
        fireEvent.change(input, {target: {value: 'Atlantis'}});
        await screen.findByText('dog (in mammal)');
        expect(screen.queryByTestId('hierarchy-add-free-value')).toBeNull();

        // In the accepted level
        fireEvent.change(input, {target: {value: ''}});
        fireEvent.click(
            await screen.findByRole('button', {name: 'Upper level'})
        );
        await screen.findByText('bird');
        fireEvent.change(input, {target: {value: 'Atlantis'}});
        expect(
            await screen.findByText('Add "Atlantis" under animal')
        ).toBeTruthy();
    });

    it('adds no value to a list that takes none', async () => {
        renderSelect();
        await screen.findByText('plant');
        fireEvent.change(screen.getByPlaceholderText('Search…'), {
            target: {value: 'Atlantis'},
        });
        await screen.findByText('dog (in mammal)');
        expect(screen.queryByTestId('hierarchy-add-free-value')).toBeNull();
    });
});
