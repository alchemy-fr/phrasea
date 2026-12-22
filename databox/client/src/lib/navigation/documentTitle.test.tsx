import {beforeEach, describe, expect, it, vi} from 'vitest';
import {render, waitFor} from '@testing-library/react';
import {
    DocumentTitle,
    useDocumentTitleStore,
    useScreenTitle,
} from './documentTitle';

vi.mock('next/navigation', () => ({usePathname: () => '/assets'}));

function Titled({label}: {label?: string}) {
    useScreenTitle(label);

    return null;
}

function App({labels}: {labels: (string | undefined)[]}) {
    return (
        <>
            <DocumentTitle />
            {labels.map((label, i) => (
                <Titled key={i} label={label} />
            ))}
        </>
    );
}

beforeEach(() => {
    document.title = '';
    useDocumentTitleStore.setState({screens: []});
});

describe('DocumentTitle', () => {
    it('names the tab after the last screen opened', () => {
        const {rerender} = render(<App labels={[]} />);
        expect(document.title).toBe('Assets – Databox');

        rerender(<App labels={['My basket']} />);
        expect(document.title).toBe('My basket – Databox');
        rerender(<App labels={['My basket', 'photo.jpg']} />);
        expect(document.title).toBe('photo.jpg – Databox');

        rerender(<App labels={['My basket']} />);
        expect(document.title).toBe('My basket – Databox');
        rerender(<App labels={[]} />);
        expect(document.title).toBe('Assets – Databox');
    });

    it('keeps the screen above when a name resolves under it', () => {
        const {rerender} = render(<App labels={['Basket', 'photo.jpg']} />);
        rerender(<App labels={['My basket', 'photo.jpg']} />);

        expect(document.title).toBe('photo.jpg – Databox');
    });

    it('skips a screen which is not shown', () => {
        render(<App labels={['My basket', undefined]} />);

        expect(document.title).toBe('My basket – Databox');
    });

    it('writes the title again when Next replaces it', async () => {
        render(<App labels={['a  name']} />);
        document.title = 'Databox';

        await waitFor(() => expect(document.title).toBe('a name – Databox'));
    });
});
