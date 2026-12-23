import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {saveUrlAs} from './misc';

type FollowedLink = {
    href: string;
    download: string;
    target: string;
    attached: boolean;
};

describe('saveUrlAs', () => {
    let followed: FollowedLink[];
    // Missing from jsdom
    const objectUrls = {
        createObjectURL: URL.createObjectURL,
        revokeObjectURL: URL.revokeObjectURL,
    };

    beforeEach(() => {
        followed = [];
        // jsdom does not navigate: the links are only recorded
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(
            function (this: HTMLAnchorElement) {
                followed.push({
                    href: this.getAttribute('href') ?? '',
                    download: this.download,
                    target: this.target,
                    attached: this.isConnected,
                });
            }
        );
        URL.createObjectURL = vi.fn(() => 'blob:saved');
        URL.revokeObjectURL = vi.fn();
    });

    afterEach(() => {
        Object.assign(URL, objectUrls);
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    function stubFetch(response: Promise<Response>) {
        const fetchMock = vi.fn(() => response);
        vi.stubGlobal('fetch', fetchMock);

        return fetchMock;
    }

    it('saves the fetched file under its name', async () => {
        const fetchMock = stubFetch(Promise.resolve(new Response('content')));

        await saveUrlAs('https://files/a.jpg', 'a.jpg', 7, {attachment: true});

        expect(fetchMock).toHaveBeenCalledWith('https://files/a.jpg', {
            credentials: 'omit',
        });
        expect(followed).toEqual([
            {href: 'blob:saved', download: 'a.jpg', target: '', attached: true},
        ]);
        expect(document.querySelector('a')).toBeNull();
    });

    it('opens a file it cannot fetch in a window', async () => {
        stubFetch(Promise.reject(new TypeError('CORS')));

        await saveUrlAs('https://files/a.jpg', 'a.jpg');

        expect(followed).toEqual([
            {
                href: 'https://files/a.jpg',
                download: 'a.jpg',
                target: '_blank',
                attached: true,
            },
        ]);
    });

    it('follows an attachment it cannot fetch in the page itself, then waits', async () => {
        vi.useFakeTimers();
        stubFetch(Promise.reject(new TypeError('CORS')));
        let done = false;

        const saved = saveUrlAs('https://files/a.jpg', 'a.jpg', undefined, {
            attachment: true,
        }).then(() => {
            done = true;
        });
        await vi.advanceTimersByTimeAsync(1000);

        expect(followed).toEqual([
            {
                href: 'https://files/a.jpg',
                download: 'a.jpg',
                target: '',
                attached: true,
            },
        ]);
        expect(done).toBe(false);

        await vi.advanceTimersByTimeAsync(600);
        await saved;

        expect(done).toBe(true);
        expect(document.querySelector('a')).toBeNull();
    });

    it('does not buffer a file too big for the memory', async () => {
        const fetchMock = stubFetch(Promise.resolve(new Response('content')));

        await saveUrlAs('https://files/big.mov', 'big.mov', 600 * 1024 * 1024);

        expect(fetchMock).not.toHaveBeenCalled();
        expect(followed.map(l => l.target)).toEqual(['_blank']);
    });
});
