export function uniqueId(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }

    return Math.random().toString(36).slice(2);
}

export function shortId(): string {
    return Math.random().toString(36).slice(2, 9);
}

export function deepEquals(a: unknown, b: unknown): boolean {
    if (a === b) {
        return true;
    }
    if (
        typeof a !== 'object' ||
        typeof b !== 'object' ||
        a === null ||
        b === null
    ) {
        return false;
    }
    if (Array.isArray(a) !== Array.isArray(b)) {
        return false;
    }
    const ka = Object.keys(a as object);
    const kb = Object.keys(b as object);
    if (ka.length !== kb.length) {
        return false;
    }

    return ka.every(k => deepEquals((a as any)[k], (b as any)[k]));
}

export function isDefined<T>(v: T | null | undefined): v is T {
    return v !== null && v !== undefined;
}

export function stopPropagation(e: {stopPropagation(): void}): void {
    e.stopPropagation();
}

export function clamp(v: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, v));
}

export async function copyToClipboard(text: string): Promise<void> {
    await navigator.clipboard.writeText(text);
}

/**
 * Whether the URL may be opened or linked: http(s) only, never `javascript:` or `data:`.
 */
export function isHttpUrl(url: string | null | undefined): url is string {
    if (!url) {
        return false;
    }
    try {
        return ['http:', 'https:'].includes(
            new URL(url, window.location.href).protocol
        );
    } catch {
        return false;
    }
}

export function downloadUrl(url: string, filename?: string): void {
    const a = document.createElement('a');
    a.href = url;
    if (filename) {
        a.download = filename;
    }
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

/** Above this size, a file is not buffered in memory to be saved */
const maxBufferedDownloadSize = 500 * 1024 * 1024;

/** Delay after a download started by navigation, before the next one */
const navigationDownloadDelay = 1500;

/**
 * Saves the file at `url` under `filename`. A cross-origin URL ignores the
 * `download` attribute of a link (the browser opens images, PDFs… instead
 * of saving them), so the file is fetched and saved from memory; it falls
 * back to opening the URL when it cannot be fetched (CORS) or is too big.
 *
 * With `attachment`, the URL is known to serve the file as an attachment:
 * the fallback follows it in the page itself, which the download does not
 * leave, instead of opening a window. It then waits before resolving, as
 * two navigations too close cancel each other.
 */
export async function saveUrlAs(
    url: string,
    filename: string,
    size?: number,
    {attachment = false}: {attachment?: boolean} = {}
): Promise<void> {
    if (!size || size <= maxBufferedDownloadSize) {
        try {
            const res = await fetch(url, {credentials: 'omit'});
            if (res.ok) {
                const objectUrl = URL.createObjectURL(await res.blob());
                const a = document.createElement('a');
                a.href = objectUrl;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);

                return;
            }
        } catch {
            // Falls back to the plain link below
        }
    }
    if (!attachment) {
        downloadUrl(url, filename);

        return;
    }
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.rel = 'noopener noreferrer';
    document.body.appendChild(a);
    a.click();
    a.remove();
    await new Promise(resolve => setTimeout(resolve, navigationDownloadDelay));
}

/**
 * Runs async tasks with a maximum concurrency, preserving result order.
 */
export async function runWithConcurrency<T>(
    tasks: (() => Promise<T>)[],
    concurrency: number
): Promise<T[]> {
    const results: T[] = new Array(tasks.length);
    let cursor = 0;

    async function worker(): Promise<void> {
        while (cursor < tasks.length) {
            const index = cursor++;
            results[index] = await tasks[index]();
        }
    }

    await Promise.all(
        Array.from({length: Math.min(concurrency, tasks.length)}, worker)
    );

    return results;
}

export function debounce<A extends unknown[]>(
    fn: (...args: A) => void,
    wait: number
): ((...args: A) => void) & {cancel: () => void} {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const debounced = (...args: A) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), wait);
    };
    debounced.cancel = () => clearTimeout(timer);

    return debounced;
}
