'use client';

import {PropsWithChildren, useEffect, useRef, useState} from 'react';
import {useTheme} from 'next-themes';
import {useTranslation} from 'react-i18next';
import {useAuth} from '@/lib/auth/AuthProvider';
import {usePreferencesStore} from './store';
import {resolveSharedThemeChoice} from './sharedTheme';
import {FullPageLoader} from '@alchemy/ui/ui/loader';
import {setApiLocales} from '@/lib/api/http';
import {useThemeStore} from '@alchemy/theme/themeStore';
import {readThemeCookies} from '@alchemy/theme/themeCookies';
import {useProfileStore} from '@/features/profiles/profileStore';
import {hydrateDefinitions} from '@/features/attributes/definitionsCache';

const sharedAppearance = () => readThemeCookies().appearance;
const sharedPalette = () => readThemeCookies().theme;

/**
 * Applies a theme preference (`theme`: appearance, `palette`: theme) once the
 * preferences are loaded. The choice shared by the apps wins at first (see
 * resolveSharedThemeChoice); the later changes of the preference (theme
 * menu, display profile…) are applied as they come.
 */
function useThemePreference(
    loaded: boolean,
    name: 'theme' | 'palette',
    shared: () => string | undefined,
    apply: (value: string) => void
) {
    const preference = usePreferencesStore(s => s.preferences[name]);
    const updatePreference = usePreferencesStore(s => s.updatePreference);
    // Each value is handled once: next-themes's setTheme changes identity
    // with the current theme, re-running this effect would revert a change
    // made on purpose without the preference (e.g. a preview). Null until
    // the shared choice is resolved.
    const handled = useRef<string | null>(null);
    useEffect(() => {
        if (!loaded) {
            return;
        }
        if (handled.current === null) {
            const choice = resolveSharedThemeChoice(shared(), preference);
            handled.current = choice.persist ?? preference ?? '';
            if (choice.persist) {
                void updatePreference(name, choice.persist);
            }
            if (choice.apply) {
                apply(choice.apply);
            }

            return;
        }
        if (preference && preference !== handled.current) {
            handled.current = preference;
            apply(preference);
        }
    }, [loaded, name, preference, shared, apply, updatePreference]);
}

/**
 * Loads server-side user preferences once the session is known, then applies
 * the persisted theme (unless another one was chosen in an app of the stack
 * meanwhile) / data locale before rendering the app, and loads the
 * display profile they select (the attribute lists, grid cards and default
 * search filters follow it) before the first search. The attribute
 * definitions cached in the tab are restored first too, so that the first
 * render already shows their labels.
 */
export function UserPreferencesGate({children}: PropsWithChildren) {
    const {status, user} = useAuth();
    const {loaded, load, preferences, authenticated} = usePreferencesStore();
    const {setTheme} = useTheme();
    const {t, i18n} = useTranslation();

    useEffect(() => {
        if (status !== 'loading') {
            void load(status === 'authenticated');
        }
    }, [status, load]);

    // The profile store reads the selected profile from the preferences
    const loadProfiles = useProfileStore(s => s.load);
    // Only the first load holds the app back: a later one must not unmount it
    const [profilesReady, setProfilesReady] = useState(false);
    useEffect(() => {
        if (loaded && authenticated) {
            // A failure leaves the app without profile, not stuck loading
            loadProfiles()
                .catch(() => undefined)
                .finally(() => setProfilesReady(true));
        }
    }, [loaded, authenticated, loadProfiles]);

    // Called again when the language or the user changes without reload:
    // the labels and the visible definitions depend on them. Only the first
    // hydration holds the app back.
    const definitionsUser = user?.id ?? 'anonymous';
    const language = i18n.language;
    const [definitionsHydrated, setDefinitionsHydrated] = useState(false);
    useEffect(() => {
        if (loaded) {
            void hydrateDefinitions({user: definitionsUser, locale: language});
            setDefinitionsHydrated(true);
        }
    }, [loaded, definitionsUser, language]);

    const setPalette = useThemeStore(s => s.setTheme);
    useThemePreference(loaded, 'theme', sharedAppearance, setTheme);
    useThemePreference(loaded, 'palette', sharedPalette, setPalette);

    useEffect(() => {
        setApiLocales({data: preferences.dataLocale});
    }, [preferences.dataLocale]);

    if (!loaded || !definitionsHydrated || (authenticated && !profilesReady)) {
        return (
            <FullPageLoader
                label={t('preferences.loading', 'Loading user preferences…')}
            />
        );
    }

    return <>{children}</>;
}
