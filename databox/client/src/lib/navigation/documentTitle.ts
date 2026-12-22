'use client';

import {useEffect, useId} from 'react';
import {usePathname} from 'next/navigation';
import {useTranslation} from 'react-i18next';
import {create} from 'zustand';
import {APP_NAME} from '@/lib/seo/app';

type State = {
    /** The titled screens mounted, the last mounted last */
    screens: {id: string; label: string}[];
    setTitle: (id: string, label: string | undefined) => void;
};

export const useDocumentTitleStore = create<State>(set => ({
    screens: [],
    // Updating a title keeps the position of its screen: a name resolving
    // later must not take over a screen opened above
    setTitle: (id, label) =>
        set(s => {
            if (!label) {
                return s.screens.some(e => e.id === id)
                    ? {screens: s.screens.filter(e => e.id !== id)}
                    : s;
            }

            return {
                screens: s.screens.some(e => e.id === id)
                    ? s.screens.map(e => (e.id === id ? {id, label} : e))
                    : [...s.screens, {id, label}],
            };
        }),
}));

/**
 * Names the browser tab after a screen, for as long as it is mounted. The last
 * one mounted wins; `undefined` while the screen is not shown. A screen with a
 * `usePageTrail()` has it already.
 */
export function useScreenTitle(label: string | undefined): void {
    const id = useId();
    const setTitle = useDocumentTitleStore(s => s.setTitle);

    useEffect(() => {
        setTitle(id, label);
    }, [id, label, setTitle]);
    useEffect(() => () => setTitle(id, undefined), [id, setTitle]);
}

/**
 * Writes the title of the browser tab: `<screen> – Databox`. The search is
 * left out on purpose: what is typed there does not go to the history of the
 * browser.
 *
 * Next owns the `<title>` element too (the metadata of the routes) and writes
 * it again on a navigation, at a time of its own: the head is observed.
 */
export function DocumentTitle(): null {
    const {t} = useTranslation();
    const pathname = usePathname();
    const label = useDocumentTitleStore(
        s => s.screens[s.screens.length - 1]?.label
    );
    // `document.title` reads back with its spaces collapsed: written as is, a
    // name with two spaces would never match and the observer would loop
    const title = `${label ?? t('nav.assets', 'Assets')} – ${APP_NAME}`
        .replace(/\s+/g, ' ')
        .trim();

    useEffect(() => {
        const apply = () => {
            if (document.title !== title) {
                document.title = title;
            }
        };
        apply();
        const observer = new MutationObserver(apply);
        observer.observe(document.head, {
            childList: true,
            subtree: true,
            characterData: true,
        });

        return () => observer.disconnect();
        // The pathname: a history entry gets the title when it is entered
    }, [title, pathname]);

    return null;
}
