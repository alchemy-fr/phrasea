import type {TFunction} from 'i18next';

/** The name to show for a profile, a label standing in for an empty one */
export function profileName(
    profile: {name?: string | null},
    t: TFunction
): string {
    return profile.name?.trim() || t('profile.untitled', 'Untitled profile');
}
