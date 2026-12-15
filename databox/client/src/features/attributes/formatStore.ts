import {create} from 'zustand';
import {useCallback} from 'react';

type ProfileOverride = {
    /** The format imposed by the profile when the override was chosen */
    base: string;
    format: string;
};

type State = {
    byType: Record<string, string>;
    byDefinition: Record<string, string>;
    profileOverrides: Record<string, ProfileOverride>;
    setTypeFormat: (type: string, format: string) => void;
    setDefinitionFormat: (definitionId: string, format: string) => void;
    setProfileOverride: (
        definitionId: string,
        base: string,
        format: string
    ) => void;
};

/**
 * Session-scoped display format choices (per attribute type, overridable per
 * definition). Changing a format from the "eye" button rotates through the
 * type's available formats.
 *
 * A format imposed by the display profile is never replaced by these choices:
 * the "eye" overrides it temporarily instead, for as long as the profile
 * imposes that same format.
 */
export const useAttributeFormatStore = create<State>(set => ({
    byType: {},
    byDefinition: {},
    profileOverrides: {},
    setTypeFormat: (type, format) =>
        set(s => ({byType: {...s.byType, [type]: format}})),
    setDefinitionFormat: (definitionId, format) =>
        set(s => ({byDefinition: {...s.byDefinition, [definitionId]: format}})),
    setProfileOverride: (definitionId, base, format) =>
        set(s => {
            const profileOverrides = {...s.profileOverrides};
            if (format === base) {
                delete profileOverrides[definitionId];
            } else {
                profileOverrides[definitionId] = {base, format};
            }

            return {profileOverrides};
        }),
}));

export function useAttributeFormats() {
    const byType = useAttributeFormatStore(s => s.byType);
    const byDefinition = useAttributeFormatStore(s => s.byDefinition);
    const profileOverrides = useAttributeFormatStore(s => s.profileOverrides);
    const setTypeFormat = useAttributeFormatStore(s => s.setTypeFormat);
    const setDefinitionFormat = useAttributeFormatStore(
        s => s.setDefinitionFormat
    );
    const setProfileOverride = useAttributeFormatStore(
        s => s.setProfileOverride
    );

    const getFormat = useCallback(
        (type: string, definitionId?: string): string | undefined =>
            (definitionId ? byDefinition[definitionId] : undefined) ??
            byType[type],
        [byType, byDefinition]
    );

    const getProfileOverride = useCallback(
        (definitionId: string, profileFormat: string): string | undefined => {
            const override = profileOverrides[definitionId];

            return override?.base === profileFormat
                ? override.format
                : undefined;
        },
        [profileOverrides]
    );

    return {
        getFormat,
        setTypeFormat,
        setDefinitionFormat,
        getProfileOverride,
        setProfileOverride,
    };
}
