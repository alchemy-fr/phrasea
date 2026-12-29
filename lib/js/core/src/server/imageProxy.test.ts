// @vitest-environment node
import {describe, expect, it, vi} from 'vitest';
import {
    IMAGE_PROXY_MAX_BYTES,
    isFromOrigins,
    proxyImage,
    stackImageOrigins,
} from './imageProxy';

function answer(
    status: number,
    contentType: string | undefined,
    body = Buffer.from('PNG')
) {
    return vi.fn().mockResolvedValue({
        status,
        headers: contentType ? {'content-type': contentType} : {},
        body,
    });
}

describe('proxyImage', () => {
    it('serves the image with caching headers', async () => {
        const get = answer(200, 'image/png; charset=binary');
        const res = await proxyImage('https://s3/thumb.png?sig=1', {
            verifySsl: false,
            trustedOrigins: ['https://s3'],
            get,
        });
        expect(res.status).toBe(200);
        expect(res.headers.get('Content-Type')).toBe('image/png');
        expect(res.headers.get('Cache-Control')).toBe('public, max-age=3600');
        expect(res.headers.get('X-Robots-Tag')).toBe('noindex');
        expect(Buffer.from(await res.arrayBuffer()).toString()).toBe('PNG');
        expect(get).toHaveBeenCalledWith('https://s3/thumb.png?sig=1', {
            headers: {Accept: 'image/*'},
            rejectUnauthorized: false,
            timeout: 5000,
            maxBytes: IMAGE_PROXY_MAX_BYTES,
            publicOnly: false,
        });
    });

    it('only fetches a URL outside the storage of the stack from the public network', async () => {
        for (const url of [
            'http://169.254.169.254/latest/meta-data',
            'https://files.example.com/a.png',
            'https://s3.evil.test/a.png',
            'http://s3/a.png',
            'https://s3:8443/a.png',
        ]) {
            const get = answer(200, 'image/png');
            await proxyImage(url, {
                verifySsl: true,
                trustedOrigins: ['https://s3'],
                get,
            });
            expect(get.mock.calls[0][1].publicOnly, url).toBe(true);
        }
    });

    it('answers 404 to anything but an image', async () => {
        for (const get of [
            answer(200, 'text/html'),
            answer(200, undefined),
            answer(200, 'image/svg+xml'),
            answer(403, 'image/png'),
            vi.fn().mockRejectedValue(new Error('timeout')),
        ]) {
            const res = await proxyImage('https://s3/x', {
                verifySsl: true,
                trustedOrigins: [],
                get,
            });
            expect(res.status).toBe(404);
            expect(res.headers.get('X-Robots-Tag')).toBe('noindex');
        }
    });
});

describe('stackImageOrigins', () => {
    it('lists the buckets, the CDN and the API', () => {
        expect(
            stackImageOrigins(
                {
                    CONFIGURATOR_S3_ENDPOINT: 'https://s3.test:9000/',
                    CLOUD_FRONT_URL: 'https://cdn.test/files',
                },
                'https://api.test/'
            )
        ).toEqual([
            'https://s3.test:9000',
            'https://*.s3.test:9000',
            'https://cdn.test',
            'https://api.test',
        ]);
        expect(
            stackImageOrigins(
                {
                    CONFIGURATOR_S3_ENDPOINT: 'https://s3.test',
                    CONFIGURATOR_S3_USE_PATH_STYLE_ENDPOINT: 'true',
                },
                undefined
            )
        ).toEqual(['https://s3.test']);
    });
});

describe('isFromOrigins', () => {
    const origins = ['https://s3.test:9000', 'https://*.s3.test:9000'];

    it('matches an origin and the subdomains of a wildcard one', () => {
        expect(isFromOrigins('https://s3.test:9000/b/a.png?x=1', origins)).toBe(
            true
        );
        expect(isFromOrigins('https://b.s3.test:9000/a.png', origins)).toBe(
            true
        );
    });

    it('refuses any other scheme, host or port', () => {
        for (const url of [
            'http://s3.test:9000/a.png',
            'https://s3.test/a.png',
            'https://s3.test:9000.evil.test/a.png',
            'https://evil-s3.test:9000/a.png',
            'https://.s3.test:9000/a.png',
            'https://s3.test:9000@evil.test/a.png',
            'not a url',
        ]) {
            expect(isFromOrigins(url, origins), url).toBe(false);
        }
    });
});
