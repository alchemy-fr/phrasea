import ky, {
    HTTPError,
    isHTTPError,
    isTimeoutError as isKyTimeoutError,
    type KyInstance,
    type Options,
} from 'ky';
import {getConfig} from '@/lib/config/ConfigProvider';
import {getAuthClient} from '@/lib/auth/client';
import {getImpersonation, IMPERSONATION_HEADER} from '@/lib/auth/impersonation';
import {ApiError, isApiError} from '@alchemy/ui/utils/errors';
import {isApiUrl} from '@alchemy/core/api/isApiUrl';

export type QueryParams = Record<string, unknown>;

export type RequestOptions = {
    params?: QueryParams;
    /** Do not attach the bearer token (e.g. S3 presigned URLs, public share) */
    anonymous?: boolean;
    /** Act as the signed-in admin even while impersonating another user */
    asRealUser?: boolean;
    signal?: AbortSignal;
    headers?: Record<string, string | undefined>;
    json?: unknown;
    body?: BodyInit;
    timeout?: number | false;
    /** Let the request outlive the page (sent while it unloads) */
    keepalive?: boolean;
};

export {ApiError, isAbortError, isApiError} from '@alchemy/ui/utils/errors';

/**
 * The API did not answer in time: the client gave up waiting, or the gateway
 * did (504).
 */
export function isTimeoutError(e: unknown): boolean {
    return isKyTimeoutError(e) || isApiError(e, 504);
}

/**
 * Serializes query params the way Symfony expects them:
 * arrays => `key[]=v`, objects => `key[sub]=v`, booleans => `true|false`.
 */
export function buildSearchParams(
    params: QueryParams | undefined,
    target = new URLSearchParams(),
    prefix?: string
): URLSearchParams {
    if (!params) {
        return target;
    }
    for (const [key, value] of Object.entries(params)) {
        if (value === undefined || value === null) {
            continue;
        }
        const name = prefix ? `${prefix}[${key}]` : key;
        if (Array.isArray(value)) {
            value.forEach(v => {
                if (v !== undefined && v !== null) {
                    target.append(`${name}[]`, String(v));
                }
            });
        } else if (typeof value === 'object') {
            buildSearchParams(value as QueryParams, target, name);
        } else {
            target.append(name, String(value));
        }
    }

    return target;
}

let dataLocale: string | undefined;
let uiLocale = 'en';

export function setApiLocales(locales: {
    ui?: string;
    data?: string | undefined;
}): void {
    if (locales.ui) {
        uiLocale = locales.ui;
    }
    if ('data' in locales) {
        dataLocale = locales.data;
    }
}

type Context = {anonymous?: boolean; asRealUser?: boolean; retried?: boolean};

let instance: KyInstance | undefined;

function createInstance(): KyInstance {
    const config = getConfig();

    return ky.create({
        prefix: config.apiUrl,
        // The dev API (debug kernel, profiler, Xdebug) is far slower; nginx
        // waits up to 600 s for PHP-FPM
        timeout: config.devMode ? 300_000 : 60_000,
        retry: {
            limit: 2,
            methods: ['get', 'head', 'options'],
            // No 504: the gateway already waited as long as it could, and
            // replaying the request only loads an API that is saturated
            statusCodes: [408, 429, 502, 503],
        },
        hooks: {
            beforeRequest: [
                async ({request, options}) => {
                    const ctx = options.context as Context;
                    // ky also sends absolute URLs (S3, presigned, third
                    // parties): the token is for the API only
                    if (
                        !ctx.anonymous &&
                        isApiUrl(request.url, config.apiUrl)
                    ) {
                        const token = await getAuthClient()
                            .getAccessToken()
                            .catch(() => undefined);
                        if (token) {
                            request.headers.set(
                                'Authorization',
                                `Bearer ${token}`
                            );
                            const impersonated = ctx.asRealUser
                                ? undefined
                                : getImpersonation();
                            if (impersonated) {
                                request.headers.set(
                                    IMPERSONATION_HEADER,
                                    impersonated.id
                                );
                            }
                        }
                    }
                    if (!request.headers.has('Accept')) {
                        request.headers.set(
                            'Accept',
                            'application/ld+json, application/json'
                        );
                    }
                    const languages =
                        typeof navigator !== 'undefined'
                            ? navigator.languages.filter(l => l !== uiLocale)
                            : [];
                    request.headers.set(
                        'Accept-Language',
                        [uiLocale, ...languages].join(', ')
                    );
                    if (dataLocale) {
                        request.headers.set('X-Data-Locale', dataLocale);
                    }
                },
            ],
            afterResponse: [
                async ({request, options, response}) => {
                    const ctx = options.context as Context;
                    if (
                        response.status === 401 &&
                        !ctx.anonymous &&
                        !ctx.retried &&
                        isApiUrl(request.url, config.apiUrl)
                    ) {
                        const auth = getAuthClient();
                        if (auth.hasSession()) {
                            const tokens = await auth
                                .refresh()
                                .catch(() => undefined);
                            if (tokens) {
                                const retried = new Request(request, {
                                    headers: new Headers(request.headers),
                                });
                                retried.headers.set(
                                    'Authorization',
                                    `Bearer ${tokens.accessToken}`
                                );

                                return ky(retried, {
                                    ...(options as Options),
                                    prefix: '',
                                    context: {...ctx, retried: true},
                                });
                            }
                        }
                    }

                    return response;
                },
            ],
            beforeError: [
                ({error}) => {
                    if (!isHTTPError(error)) {
                        return error;
                    }
                    const {response} = error;
                    const data: any =
                        typeof error.data === 'object' ? error.data : undefined;
                    const message =
                        data?.detail ??
                        data?.description ??
                        data?.message ??
                        data?.error_description ??
                        (typeof error.data === 'string' && error.data
                            ? error.data
                            : undefined) ??
                        `${response.status} ${response.statusText}`;

                    return new ApiError(
                        message,
                        response.status,
                        data ?? error.data,
                        response
                    );
                },
            ],
        },
    });
}

export function getHttp(): KyInstance {
    return (instance ??= createInstance());
}

function isAbsolute(path: string): boolean {
    return /^https?:\/\//.test(path);
}

function toKyOptions(
    {
        params,
        anonymous,
        asRealUser,
        signal,
        headers,
        json,
        body,
        timeout,
        keepalive,
    }: RequestOptions,
    method: string,
    url: string
): Options {
    const h: Record<string, string> = {};
    Object.entries(headers ?? {}).forEach(([k, v]) => {
        if (v !== undefined) {
            h[k] = v;
        }
    });

    const options: Options = {
        method,
        searchParams: params ? buildSearchParams(params) : undefined,
        signal,
        headers: h,
        json,
        body,
        timeout,
        keepalive,
        context: {anonymous, asRealUser} satisfies Context,
        ...(isAbsolute(url) ? {prefix: ''} : {}),
    };

    // ky merges a key set to `undefined` as an override: `timeout: undefined`
    // would replace the instance timeout with ky's 10 s default
    return Object.fromEntries(
        Object.entries(options).filter(([, v]) => v !== undefined)
    ) as Options;
}

async function request<T>(
    method: string,
    path: string,
    options: RequestOptions = {}
): Promise<T> {
    const response = await getHttp()(path, toKyOptions(options, method, path));
    if (response.status === 204) {
        return undefined as T;
    }
    const contentType = response.headers.get('content-type') ?? '';
    const text = await response.text();
    if (contentType.includes('json')) {
        // Some actions (e.g. `/sort`) answer 200 with an empty body
        return (text ? JSON.parse(text) : undefined) as T;
    }

    return text as unknown as T;
}

export const api = {
    get: <T>(path: string, options?: RequestOptions) =>
        request<T>('get', path, options),
    post: <T>(path: string, json?: unknown, options?: RequestOptions) =>
        request<T>('post', path, {...options, json: json ?? {}}),
    put: <T>(path: string, json?: unknown, options?: RequestOptions) =>
        request<T>('put', path, {...options, json: json ?? {}}),
    patch: <T>(path: string, json?: unknown, options?: RequestOptions) =>
        request<T>('patch', path, {
            ...options,
            json,
            headers: {
                'Content-Type': 'application/merge-patch+json',
                ...options?.headers,
            },
        }),
    delete: <T = void>(path: string, options?: RequestOptions) =>
        request<T>('delete', path, options),
    /** Raw fetch giving access to the Response (blobs, headers) */
    raw: (path: string, options: RequestOptions & {method?: string} = {}) =>
        getHttp()(path, toKyOptions(options, options.method ?? 'get', path)),
};

export {HTTPError};
