import 'server-only';
import {originOf, stackFileSources} from '../security/csp';
import {httpGetBuffer, type HttpGetBuffer} from './http';

export const IMAGE_PROXY_MAX_BYTES = 5 * 1024 * 1024;

function notFound(): Response {
    return new Response(null, {
        status: 404,
        headers: {'X-Robots-Tag': 'noindex'},
    });
}

/**
 * Where the stack itself serves its files from: the buckets
 * (`CONFIGURATOR_S3_ENDPOINT`, `CLOUD_FRONT_URL`) and the API of the client.
 * CSP source expressions, as `stackFileSources`.
 */
export function stackImageOrigins(
    env: Record<string, string | undefined>,
    apiUrl: string | undefined
): string[] {
    return [...stackFileSources(env), originOf(apiUrl)].filter(
        (origin): origin is string => origin !== undefined
    );
}

/** Whether a URL is served by one of the origins (`https://host`, `https://*.host`) */
export function isFromOrigins(url: string, origins: string[]): boolean {
    const origin = originOf(url);
    if (!origin) {
        return false;
    }

    return origins.some(source => {
        if (!source.includes('://*.')) {
            return source === origin;
        }
        const [scheme, suffix] = source.split('://*');

        return (
            origin.startsWith(`${scheme}://`) &&
            origin.endsWith(suffix) &&
            origin.length > scheme.length + 3 + suffix.length
        );
    });
}

/**
 * Serves an image fetched from the storage under a stable URL of the client:
 * the URLs of the API are signed for about an hour, while the link previews
 * (Open Graph) are cached much longer by the robots. The URL must come from
 * an answer of the API, never from the request.
 *
 * A file may be stored as a URL its owner chose: outside `trustedOrigins`
 * (the storage of the stack, wherever it is), a URL is only fetched from the
 * public Internet, never from the network of the client.
 */
export async function proxyImage(
    url: string,
    {
        verifySsl,
        trustedOrigins,
        get = httpGetBuffer,
        maxBytes = IMAGE_PROXY_MAX_BYTES,
        timeout = 5_000,
    }: {
        verifySsl: boolean;
        trustedOrigins: string[];
        get?: HttpGetBuffer;
        maxBytes?: number;
        timeout?: number;
    }
): Promise<Response> {
    let res: Awaited<ReturnType<HttpGetBuffer>>;
    try {
        res = await get(url, {
            headers: {Accept: 'image/*'},
            rejectUnauthorized: verifySsl,
            timeout,
            maxBytes,
            publicOnly: !isFromOrigins(url, trustedOrigins),
        });
    } catch {
        return notFound();
    }
    const contentType = String(res.headers['content-type'] ?? '')
        .split(';')[0]
        .trim()
        .toLowerCase();
    // An SVG could run scripts once served from the origin of the client,
    // and the link previews do not display it anyway
    if (
        res.status !== 200 ||
        !contentType.startsWith('image/') ||
        contentType.includes('svg')
    ) {
        return notFound();
    }

    return new Response(new Uint8Array(res.body), {
        status: 200,
        headers: {
            'Content-Type': contentType,
            'Content-Length': String(res.body.length),
            'Cache-Control': 'public, max-age=3600',
            'X-Content-Type-Options': 'nosniff',
            'X-Robots-Tag': 'noindex',
        },
    });
}
