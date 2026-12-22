'use client';

import {useEffect, useRef, useState, useSyncExternalStore} from 'react';
import {usePathname, useSearchParams} from 'next/navigation';
import {
    initMatomo,
    isCookieConsentRequired,
    setUserId,
    trackPageView,
    type MatomoConfig,
} from './matomo';
import {
    redactUrl as defaultRedactUrl,
    type UrlRedactor,
} from '../privacy/redactUrl';
import {CookieConsentBanner} from './CookieConsentBanner';
import {getSnapshot, subscribe} from './cookieConsent';

/**
 * Whether the hits may identify the user: the cookies are accepted, or the
 * visitor is not asked about them. Without consent, the audience is measured
 * anonymously, as the banner says.
 */
function isUserIdAllowed(): boolean {
    return (
        !isCookieConsentRequired() || getSnapshot().consent?.granted === true
    );
}

/**
 * Path sent to Matomo for a page, or undefined when the page is not tracked:
 * the OAuth callback carries the authorization code.
 */
export function getTrackedPath(
    pathname: string,
    query: string
): string | undefined {
    if (pathname.startsWith('/auth/')) {
        return undefined;
    }

    return query ? `${pathname}?${query}` : pathname;
}

/**
 * Sends the page views and the user id to Matomo when the stack configures
 * it (`matomo`). Renders the cookie consent banner, shown when the visitor is
 * to be asked (`matomo.cookieConsent`).
 *
 * Next navigates without reloading the page: the URL, the referrer and the
 * title (`title`, or the one of the document) are given to Matomo before every
 * page view. Page views wait for the session to be resolved (`authResolved`),
 * to come with the user id. The user id is only sent when the cookies are
 * accepted, or when the visitor is not asked about them.
 *
 * The secrets of the path (`redactUrl`) are masked after `trackedPath`.
 */
export function MatomoTracker({
    matomo,
    userId,
    authResolved,
    trackedPath = getTrackedPath,
    redactUrl = defaultRedactUrl,
    title,
}: {
    matomo: MatomoConfig | undefined;
    userId: string | undefined;
    authResolved: boolean;
    /** What is sent of a URL, `getTrackedPath` by default */
    trackedPath?: (pathname: string, query: string) => string | undefined;
    /** Masks the secrets of the URLs, `redactUrl` by default */
    redactUrl?: UrlRedactor;
    /** What is sent as the title of every page, the document title by default */
    title?: string;
}) {
    const pathname = usePathname();
    const query = useSearchParams().toString();
    const history = useRef<{url?: string; referrer?: string}>({});
    const [ready] = useState(() => {
        if (matomo) {
            initMatomo(matomo);
        }

        return Boolean(matomo);
    });

    const userIdAllowed = useSyncExternalStore(
        subscribe,
        isUserIdAllowed,
        () => false
    );

    useEffect(() => {
        if (ready && authResolved) {
            setUserId(userIdAllowed ? userId : undefined);
        }
    }, [ready, authResolved, userId, userIdAllowed]);

    useEffect(() => {
        if (!ready || !authResolved) {
            return;
        }
        const path = trackedPath(pathname, query);
        if (!path) {
            return;
        }
        const url = `${window.location.origin}${redactUrl(path)}`;
        // Effects may run twice for the same URL (strict mode)
        if (history.current.url !== url) {
            history.current = {url, referrer: history.current.url};
        }
        const {referrer} = history.current;

        // Next updates the document title after the navigation has rendered
        const timeout = setTimeout(() => {
            trackPageView(url, title ?? document.title, referrer);
        }, 0);

        return () => clearTimeout(timeout);
    }, [ready, authResolved, pathname, query, trackedPath, redactUrl, title]);

    return ready ? <CookieConsentBanner /> : null;
}
