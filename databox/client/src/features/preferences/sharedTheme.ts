export type SharedThemeChoice = {
    /** The preference to apply to the page */
    apply?: string;
    /** The value to save in the preference */
    persist?: string;
};

/**
 * The theme choices (appearance, theme) are shared by the apps of the stack
 * through cookies (`@alchemy/theme/themeCookies`), already applied to the
 * page: the latest choice, made in any app, wins over the user preference,
 * which is updated. The preference is only applied in a browser without
 * shared choice yet; the theme manager then shares it.
 */
export function resolveSharedThemeChoice(
    shared: string | undefined,
    preference: string | undefined
): SharedThemeChoice {
    if (shared) {
        return shared === preference ? {} : {persist: shared};
    }

    return preference ? {apply: preference} : {};
}
