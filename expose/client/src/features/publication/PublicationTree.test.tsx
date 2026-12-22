import {describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, within} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Publication} from '@/types/api';
import {PublicationTree} from './PublicationTree';

const current: Publication = {
    id: 'a2',
    slug: 'a-2',
    title: 'A.2',
    authorized: true,
    children: [{id: 'a21', title: 'A.2.1'}],
};

function renderTree(publication: Publication, onNavigate?: () => void) {
    render(
        <I18nextProvider i18n={createI18n('en')}>
            <PublicationTree
                publication={publication}
                onNavigate={onNavigate}
            />
        </I18nextProvider>
    );
}

const labels = () => screen.getAllByRole('link').map(link => link.textContent);

const currentLabels = () =>
    screen
        .getAllByRole('link')
        .filter(link => link.getAttribute('aria-current') === 'page')
        .map(link => link.textContent);

describe('PublicationTree', () => {
    it('lists the siblings in order, the publication in place of its IRI', () => {
        renderTree({
            ...current,
            parent: {
                id: 'a',
                title: 'A',
                children: [
                    {id: 'a1', title: 'A.1'},
                    '/publications/a2',
                    {id: 'a3', title: 'A.3'},
                ],
            },
        });

        expect(labels()).toEqual(['A', 'A.1', 'A.2', 'A.2.1', 'A.3']);
        expect(currentLabels()).toEqual(['A.2']);

        const item = screen.getByRole('link', {name: 'A.2'}).closest('li')!;
        expect(
            within(item)
                .getAllByRole('link')
                .map(link => link.textContent)
        ).toEqual(['A.2', 'A.2.1']);
    });

    it('shows the publication alone under a parent without children', () => {
        renderTree({...current, parent: {id: 'a', title: 'A'}});

        expect(labels()).toEqual(['A', 'A.2', 'A.2.1']);
        expect(currentLabels()).toEqual(['A.2']);
    });

    it('shows a root publication and its children', () => {
        renderTree(current);

        expect(labels()).toEqual(['A.2', 'A.2.1']);
        expect(currentLabels()).toEqual(['A.2']);
    });

    it('leads to a sibling', () => {
        const onNavigate = vi.fn();
        renderTree(
            {
                ...current,
                parent: {
                    id: 'a',
                    title: 'A',
                    children: [
                        {id: 'a1', slug: 'a-1', title: 'A.1'},
                        '/publications/a2',
                    ],
                },
            },
            onNavigate
        );

        const link = screen.getByRole('link', {name: 'A.1'});
        expect(link.getAttribute('href')).toBe('/a-1');
        link.addEventListener('click', event => event.preventDefault());
        fireEvent.click(link);
        expect(onNavigate).toHaveBeenCalledOnce();
    });
});
