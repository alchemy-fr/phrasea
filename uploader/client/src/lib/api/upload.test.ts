import {beforeEach, describe, expect, it, vi} from 'vitest';

const post = vi.fn();

vi.mock('./http', () => ({
    api: {post: (...args: unknown[]) => post(...args)},
    isApiError: () => false,
}));

import {uploadFileParts} from './upload';

const CHUNK = 10;

const PART_CONTENT_TYPE = 'application/octet-stream';

function urls(from: number, partCount: number) {
    const out: Record<string, string> = {};
    for (let n = from; n <= partCount; n++) {
        out[n] = `https://s3/part-${n}`;
    }

    return out;
}

/** Answers every PUT with its ETag and records its Content-Type */
function stubXhr() {
    const puts: {url: string; contentType?: string}[] = [];

    class FakeXhr {
        url = '';
        status = 200;
        headers: Record<string, string> = {};
        upload: {onprogress?: (e: {loaded: number}) => void} = {};
        onload?: () => void;
        open(_method: string, url: string) {
            this.url = url;
        }
        setRequestHeader(name: string, value: string) {
            this.headers[name] = value;
        }
        getResponseHeader(name: string) {
            return name === 'ETag' ? `"${this.url}"` : null;
        }
        abort() {}
        send() {
            puts.push({
                url: this.url,
                contentType: this.headers['Content-Type'],
            });
            setTimeout(() => this.onload?.());
        }
    }
    vi.stubGlobal('XMLHttpRequest', FakeXhr);

    return puts;
}

describe('uploadFileParts', () => {
    beforeEach(() => {
        post.mockReset();
        post.mockImplementation(async (path: string, body: any) =>
            path === '/uploads'
                ? {
                      id: 'up-1',
                      chunkSize: CHUNK,
                      urls: urls(1, 3),
                      partContentType: PART_CONTENT_TYPE,
                  }
                : {
                      chunkSize: CHUNK,
                      partCount: 3,
                      urls: urls(body.from, 3),
                      partContentType: PART_CONTENT_TYPE,
                  }
        );
    });

    it('sends every part with the Content-Type of the multipart upload', async () => {
        const puts = stubXhr();

        await uploadFileParts(
            new File([new Uint8Array(25)], 'a.jpg', {type: 'image/jpeg'})
        );

        expect(puts.map(p => p.contentType)).toEqual(
            Array(3).fill(PART_CONTENT_TYPE)
        );
    });

    it('sends it as well with the parts of a resumed upload', async () => {
        const puts = stubXhr();

        await uploadFileParts(
            new File([new Uint8Array(25)], 'a.jpg', {type: 'image/jpeg'}),
            {resume: {uploadId: 'up-1', parts: [{ETag: '"1"', PartNumber: 1}]}}
        );

        expect(post.mock.calls[0][0]).toBe('/uploads/up-1/parts');
        expect(puts).toEqual([
            {url: 'https://s3/part-2', contentType: PART_CONTENT_TYPE},
            {url: 'https://s3/part-3', contentType: PART_CONTENT_TYPE},
        ]);
    });
});
