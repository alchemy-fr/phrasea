import {readStackTheme} from './compile';
import {
    ClientTheme,
    declarations,
    resolveThemeFontFamily,
    THEME_LIMITS,
    themeColorVars,
    themeFontFacesCss,
} from './customTheme';
import {findThemeFont} from './fonts';

/**
 * The stylesheet of the Keycloak login pages (theme `phrasea`, parent
 * `keycloak`: PatternFly 4 `pf-c-*` components on top of PatternFly 3
 * `login-pf` / `card-pf` leftovers), served by a Next client and imported by
 * the Keycloak image (`KC_LOGIN_THEME_CSS_URL`): the sign-in, password reset,
 * OTP, information and error pages take the look of Databox and follow the
 * organisation theme of the stack configuration, in light and dark.
 *
 * Keycloak knows nothing of the appearance chosen in the clients: the dark
 * palette follows `prefers-color-scheme`. The Google fonts cannot go through
 * Next here (it renames their families), they are imported from Google.
 */

export type KeycloakThemeOptions = {
    /**
     * The image shown above the realm name when the stack configuration
     * defines no logo. A relative URL resolves against the stylesheet, so
     * against the client serving it.
     */
    logoFallback?: string;
};

/** The font list of lib/js/ui/styles/base.css, for a theme without a font */
export const SYSTEM_FONT_STACK =
    "ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

const DEFAULT_THEME: ClientTheme = {name: 'Databox', default: true, colors: {}};

const DEFAULT_LOGO_HEIGHT = '48px';

const CSS_LENGTH_RE = /^\d+(\.\d+)?(px|rem|em)$/;

/**
 * The PatternFly 4 global variables, which most components derive their
 * colors, font, sizes and radius from, mapped to the Databox tokens.
 */
const PATTERNFLY_VARS = `:root{
--pf-global--primary-color--100:var(--primary);
--pf-global--primary-color--200:color-mix(in srgb,var(--primary) 90%,var(--card));
--pf-global--primary-color--dark-100:color-mix(in srgb,var(--primary) 90%,var(--card));
--pf-global--Color--light-100:var(--primary-foreground);
--pf-global--link--Color:var(--primary);
--pf-global--link--Color--hover:color-mix(in srgb,var(--primary) 80%,var(--foreground));
--pf-global--FontFamily--sans-serif:var(--font-sans);
--pf-global--FontFamily--heading--sans-serif:var(--font-sans);
--pf-global--FontSize--xs:calc(var(--font-size)*0.786);
--pf-global--FontSize--sm:calc(var(--font-size)*0.857);
--pf-global--FontSize--md:var(--font-size);
--pf-global--FontSize--lg:calc(var(--font-size)*1.286);
--pf-global--FontSize--xl:calc(var(--font-size)*1.429);
--pf-global--FontSize--2xl:calc(var(--font-size)*1.714);
--pf-global--BorderRadius--sm:calc(var(--radius) - 2px);
--pf-global--BorderRadius--lg:calc(var(--radius) + 4px);
--pf-global--BackgroundColor--100:var(--card);
--pf-global--BackgroundColor--200:var(--muted);
--pf-global--Color--100:var(--card-foreground);
--pf-global--Color--200:var(--muted-foreground);
--pf-global--Color--300:var(--card-foreground);
--pf-global--Color--dark-100:var(--card-foreground);
--pf-global--Color--dark-200:var(--muted-foreground);
--pf-global--BorderColor--100:var(--border);
--pf-global--BorderColor--200:var(--input);
--pf-global--BorderColor--300:var(--input);
--pf-global--danger-color--100:var(--destructive);
--pf-global--danger-color--200:color-mix(in srgb,var(--destructive) 75%,var(--foreground));
--pf-global--success-color--100:var(--success);
--pf-global--success-color--200:color-mix(in srgb,var(--success) 75%,var(--foreground));
--pf-global--warning-color--100:var(--warning);
--pf-global--warning-color--200:color-mix(in srgb,var(--warning) 60%,var(--foreground));
--pf-global--info-color--100:var(--primary);
--pf-global--info-color--200:color-mix(in srgb,var(--primary) 75%,var(--foreground));
--pf-global--disabled-color--100:var(--muted-foreground);
--pf-global--disabled-color--200:var(--muted);
--pf-global--disabled-color--300:var(--muted);
}`;

/**
 * What does not go through those variables: the PatternFly 3 classes, the
 * hard-coded colors of the `keycloak` theme, and the shape of the Databox
 * components (card, fields, buttons). `<html>` bears `login-pf`; the rules
 * come after the Keycloak stylesheets, so equal specificity is enough.
 */
const KEYCLOAK_RULES = `
html.login-pf,.login-pf body{background:var(--background);color:var(--foreground)}
.login-pf body{font-family:var(--font-sans);font-size:var(--font-size);letter-spacing:var(--tracking);line-height:1.5;-webkit-font-smoothing:antialiased}
.login-pf ::selection{background:var(--selection)}
.login-pf h1,.login-pf h2,.login-pf h3,.login-pf h4,.login-pf button,.login-pf input,.login-pf select,.login-pf textarea{font-family:var(--font-sans);letter-spacing:var(--tracking)}
.login-pf a{color:var(--primary);text-decoration:none}
.login-pf a:hover,.login-pf a:focus{color:var(--pf-global--link--Color--hover);text-decoration:underline}
.login-pf hr{border:0;border-top:1px solid var(--border)}
.login-pf-page{min-height:100vh;padding:48px 16px}
.login-pf-page .login-pf-page-header{margin-bottom:24px;text-align:center}
#kc-header{color:var(--foreground);float:none;text-align:center;padding:0}
#kc-header-wrapper{padding:0 10px;color:var(--foreground);font-size:calc(var(--font-size)*1.714);font-weight:600;line-height:1.25;letter-spacing:var(--tracking);text-transform:none}
div.kc-logo-text{background:none;width:auto;height:auto;margin:0 auto}
div.kc-logo-text span{display:inline;color:var(--foreground)}
.login-pf-page .card-pf{background:var(--card);color:var(--card-foreground);border:1px solid var(--border);border-radius:calc(var(--radius) + 4px);box-shadow:0 1px 2px rgb(0 0 0 / 0.05),0 8px 24px rgb(0 0 0 / 0.06);max-width:460px;margin:0 auto;padding:32px 40px}
.login-pf-page .card-pf p,.login-pf-page .login-pf-signup,#kc-form-options .checkbox,.login-pf .subtitle,.login-pf .instruction,.kc-delete-account-list{color:var(--muted-foreground)}
.login-pf-page .login-pf-header{margin-bottom:20px}
.login-pf h1#kc-page-title{margin:0;color:var(--card-foreground);font-size:calc(var(--font-size)*1.429);font-weight:600;line-height:1.3;text-align:center}
.login-pf .pf-c-form__label,.login-pf .pf-c-form__label-text,.login-pf .control-label,.login-pf .form-group label{color:var(--card-foreground);font-size:var(--font-size);font-weight:500}
.login-pf .required{color:var(--destructive)}
.login-pf .pf-c-form__helper-text{color:var(--muted-foreground);font-size:calc(var(--font-size)*0.857)}
.login-pf .pf-c-form__helper-text.pf-m-error{color:var(--destructive)}
.login-pf .pf-c-form-control,.login-pf .form-control{height:36px;padding:4px 12px;background:var(--background);color:var(--foreground);border:1px solid var(--input);border-radius:calc(var(--radius) - 2px);box-shadow:0 1px 2px rgb(0 0 0 / 0.05);font-size:var(--font-size);transition:border-color .15s,box-shadow .15s}
.login-pf textarea.pf-c-form-control,.login-pf textarea.form-control{height:auto}
.login-pf .pf-c-form-control:hover,.login-pf .form-control:hover{border-color:var(--input)}
.login-pf .pf-c-form-control:focus,.login-pf .form-control:focus{padding:4px 12px;border-color:var(--ring);outline:none;box-shadow:0 0 0 2px color-mix(in srgb,var(--ring) 60%,transparent)}
.login-pf .pf-c-form-control::placeholder,.login-pf .form-control::placeholder{color:var(--muted-foreground)}
.login-pf .pf-c-form-control[aria-invalid=true],.login-pf .has-error .form-control{border-color:var(--destructive)}
.login-pf .pf-c-form-control:disabled,.login-pf .pf-c-form-control[readonly]{background:var(--muted);color:var(--muted-foreground)}
.login-pf .pf-c-input-group{background:transparent}
.login-pf .pf-c-input-group>.pf-c-form-control{border-top-right-radius:0;border-bottom-right-radius:0}
.login-pf .pf-c-input-group>.pf-c-button.pf-m-control{border-top-left-radius:0;border-bottom-left-radius:0;margin-left:-1px}
.login-pf input[type=checkbox],.login-pf input[type=radio]{accent-color:var(--primary)}
.login-pf .checkbox label,.login-pf .pf-c-check__label,.login-pf .pf-c-radio__label{color:var(--muted-foreground)}
.login-pf .pf-c-button{border-radius:calc(var(--radius) - 2px);font-size:var(--font-size);font-weight:500;line-height:1.5;min-height:36px;padding:6px 16px}
.login-pf .pf-c-button::after{border-radius:calc(var(--radius) - 2px)}
.login-pf .pf-c-button.pf-m-primary{background:var(--primary);color:var(--primary-foreground);border:0}
.login-pf .pf-c-button.pf-m-primary:hover,.login-pf .pf-c-button.pf-m-primary:focus{background:color-mix(in srgb,var(--primary) 90%,var(--card));color:var(--primary-foreground)}
.login-pf .pf-c-button:focus-visible{outline:none;box-shadow:0 0 0 2px color-mix(in srgb,var(--ring) 60%,transparent)}
.login-pf .pf-c-button.pf-m-primary:disabled{background:var(--muted);color:var(--muted-foreground)}
.login-pf .pf-c-button.pf-m-secondary,.login-pf .pf-c-button.btn-default,.login-pf .btn-default{background:var(--secondary);color:var(--secondary-foreground);border:0;--pf-c-button--after--BorderColor:transparent}
.login-pf .pf-c-button.pf-m-secondary:hover,.login-pf .pf-c-button.btn-default:hover,.login-pf .btn-default:hover{background:color-mix(in srgb,var(--secondary) 80%,var(--card));color:var(--secondary-foreground)}
.login-pf .pf-c-button.pf-m-link{color:var(--primary);background:transparent}
.login-pf .pf-c-button.pf-m-control{background:var(--background);color:var(--muted-foreground);border:1px solid var(--input);--pf-c-button--after--BorderColor:transparent}
.login-pf .pf-c-button.pf-m-control:hover{background:var(--accent);color:var(--accent-foreground)}
#kc-form-buttons{margin-top:20px}
.login-pf-page .login-pf-settings{align-items:center;gap:8px}
#kc-form-options .checkbox{margin:0}
.login-pf .pf-c-alert,.login-pf .alert{display:flex;gap:8px;align-items:flex-start;margin-bottom:20px;padding:10px 12px;border:1px solid var(--border);border-radius:var(--radius);background:var(--card);color:var(--card-foreground);box-shadow:none}
.login-pf .pf-c-alert .pf-c-alert__title,.login-pf .alert .kc-feedback-text{color:inherit;font-size:calc(var(--font-size)*0.929);font-weight:500;overflow-wrap:anywhere}
.login-pf .pf-c-alert.pf-m-danger,.login-pf .alert-error{border-color:color-mix(in srgb,var(--destructive) 40%,transparent);background:color-mix(in srgb,var(--destructive) 8%,var(--card));color:color-mix(in srgb,var(--destructive) 75%,var(--foreground))}
.login-pf .pf-c-alert.pf-m-warning,.login-pf .alert-warning{border-color:color-mix(in srgb,var(--warning) 50%,transparent);background:color-mix(in srgb,var(--warning) 10%,var(--card));color:color-mix(in srgb,var(--warning) 45%,var(--foreground))}
.login-pf .pf-c-alert.pf-m-success,.login-pf .alert-success{border-color:color-mix(in srgb,var(--success) 40%,transparent);background:color-mix(in srgb,var(--success) 8%,var(--card));color:color-mix(in srgb,var(--success) 70%,var(--foreground))}
.login-pf .pf-c-alert.pf-m-info,.login-pf .alert-info{border-color:color-mix(in srgb,var(--primary) 35%,transparent);background:color-mix(in srgb,var(--primary) 6%,var(--card));color:var(--card-foreground)}
.login-pf .pf-c-alert.pf-m-danger .pf-c-alert__icon,.login-pf .alert-error .pf-c-alert__icon{color:var(--destructive)}
.login-pf .pf-c-alert.pf-m-warning .pf-c-alert__icon,.login-pf .alert-warning .pf-c-alert__icon{color:var(--warning)}
.login-pf .pf-c-alert.pf-m-success .pf-c-alert__icon,.login-pf .alert-success .pf-c-alert__icon{color:var(--success)}
.login-pf .pf-c-alert.pf-m-info .pf-c-alert__icon,.login-pf .alert-info .pf-c-alert__icon{color:var(--primary)}
#kc-social-providers h2,#kc-social-providers h4,.kc-social-section h2{color:var(--muted-foreground);font-size:calc(var(--font-size)*0.857);font-weight:500}
#kc-social-providers .pf-c-button.pf-m-control,.kc-social-item{background:var(--secondary);color:var(--secondary-foreground);border:1px solid var(--border);text-decoration:none}
#kc-social-providers .pf-c-button.pf-m-control:hover,.kc-social-item:hover{background:var(--accent);color:var(--accent-foreground);text-decoration:none}
.kc-social-gray,.kc-social-provider-name{color:inherit}
#kc-info{margin:24px 0 0;padding-top:16px;border-top:1px solid var(--border)}
#kc-info-wrapper{padding:0;background:transparent;border-top:0;color:var(--muted-foreground);font-size:var(--font-size);text-align:center}
#kc-registration{margin:0;text-align:center}
#kc-locale ul{background:var(--popover);border:1px solid var(--border);border-radius:calc(var(--radius) - 2px);box-shadow:0 4px 16px rgb(0 0 0 / 0.1);padding:4px}
#kc-locale-dropdown a,#kc-locale-dropdown button{color:var(--muted-foreground);font-size:calc(var(--font-size)*0.857)}
#kc-locale-dropdown a:hover,#kc-locale-dropdown button:hover{color:var(--foreground);text-decoration:none}
#kc-locale .pf-c-dropdown__menu-item{display:block;padding:4px 8px;border-radius:calc(var(--radius) - 4px);color:var(--popover-foreground)}
#kc-locale .pf-c-dropdown__menu-item:hover{background:var(--accent);color:var(--accent-foreground)}
#kc-attempted-username{color:var(--card-foreground);font-size:calc(var(--font-size)*1.143);font-weight:600}
#reset-login,#kc-username .kc-login-tooltip{color:var(--muted-foreground)}
.kc-login-tooltip .kc-tooltip-text{background:var(--popover);color:var(--popover-foreground);border:1px solid var(--border)}
.kc-login-tooltip .kc-tooltip-text::after{border-color:transparent var(--border) transparent transparent}
.select-auth-box-parent{border-top:1px solid var(--border);color:var(--card-foreground)}
.select-auth-box-parent:hover{background:var(--accent)}
.select-auth-box-headline{color:var(--primary)}
#kc-form-webauthn .select-auth-box-headline{color:var(--card-foreground)}
.select-auth-box-desc,#kc-form-webauthn .select-auth-box-desc{color:var(--muted-foreground)}
.login-pf .pf-c-tile{background:var(--card);color:var(--card-foreground);border:1px solid var(--border);border-radius:var(--radius)}
.login-pf .pf-c-tile__input:checked+.pf-c-tile{border-color:var(--primary)}
.kc-recovery-codes-list,#kc-recovery-codes-list{background:var(--muted);border:1px solid var(--border);border-radius:var(--radius)}
.kc-recovery-codes-list li,#kc-recovery-codes-list li{color:var(--foreground);font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace}
.kc-recovery-codes-list li span{color:var(--muted-foreground)}
#kc-totp-secret-key{background:var(--muted);color:var(--foreground);border-radius:calc(var(--radius) - 2px);padding:8px 12px}
#kc-totp-supported-apps,#kc-totp-settings li{color:var(--card-foreground)}
#kc-oauth ul li{border-top-color:var(--border)}
.login-pf-page .list-view-pf .list-group-item{border-bottom-color:var(--border);background:transparent}
.login-pf-page .login-pf-page-footer,.login-pf-page .login-pf-page-footer-link{color:var(--muted-foreground)}
@media (max-width:767px){
#kc-header-wrapper{padding:0 10px;font-size:calc(var(--font-size)*1.286)}
.login-pf-page{padding:24px 12px}
.login-pf-page .card-pf{max-width:none;padding:24px 20px;border:1px solid var(--border);box-shadow:none}
#kc-locale{top:12px;right:12px}
}`;

/** The value of a CSS `url()`, quoted so that any string is safe in it */
export function cssUrl(src: string): string {
    const escaped = src
        .replace(/\\/g, '\\\\')
        .replace(/"/g, '\\"')
        .replace(/\r\n|[\r\n\f]/g, '\\a ');

    return `url("${escaped}")`;
}

/**
 * The height set next to the logo by the configurator, when it is a plain
 * length: the other inline declarations are meant for an `<img>`.
 */
function logoHeight(style: unknown): string | undefined {
    if (typeof style !== 'string') {
        return undefined;
    }
    const lengths: Record<string, string> = {};
    for (const declaration of style.split(';')) {
        const [prop, ...rest] = declaration.split(':');
        const value = rest.join(':').trim();
        if (CSS_LENGTH_RE.test(value)) {
            lengths[prop.trim().toLowerCase()] = value;
        }
    }

    return lengths['height'] ?? lengths['max-height'];
}

/**
 * The logo of the organisation (`logo` of the stack configuration), else the
 * fallback, drawn above the realm name (`displayNameHtml`).
 */
function logoCss(
    stackConfig: unknown,
    logoFallback: string | undefined
): string {
    const logo = (stackConfig as {logo?: {src?: unknown; style?: unknown}})
        ?.logo;
    let src: string | undefined;
    let height = DEFAULT_LOGO_HEIGHT;
    if (typeof logo?.src === 'string' && logo.src.trim()) {
        src = logo.src.trim();
        height = logoHeight(logo.style) ?? DEFAULT_LOGO_HEIGHT;
    } else {
        src = logoFallback;
    }
    if (!src) {
        return '';
    }

    return `#kc-header-wrapper::before{content:"";display:block;height:${height};max-width:100%;margin:0 auto 16px;background:${cssUrl(src)} center/contain no-repeat}`;
}

type KeycloakFont = {
    /** `@import` of a Google font: must open the stylesheet */
    imports: string;
    /** `@font-face` rules of an uploaded font */
    faces: string;
    stack: string;
};

function keycloakFont(theme: ClientTheme): KeycloakFont {
    const family = theme.fontFamily?.trim();
    const uploaded = theme.fonts?.filter(f => f.family === family) ?? [];
    const builtIn = uploaded.length === 0 ? findThemeFont(family) : undefined;
    if (builtIn) {
        const query = `family=${encodeURIComponent(builtIn.id)}:wght@400;500;600;700&display=swap`;

        return {
            imports: `@import url("https://fonts.googleapis.com/css2?${query}");`,
            faces: '',
            stack: `'${builtIn.id}', ${builtIn.fallback}`,
        };
    }

    return {
        imports: '',
        faces: themeFontFacesCss({fonts: uploaded}),
        stack: resolveThemeFontFamily(theme) ?? SYSTEM_FONT_STACK,
    };
}

/**
 * The stylesheet of the Keycloak login pages: the organisation theme of the
 * stack configuration as soon as there is one (whether it is the default
 * theme of the clients or not), else the base Databox palette.
 */
export function compileKeycloakThemeCss(
    stackConfig: unknown,
    {logoFallback}: KeycloakThemeOptions = {}
): string {
    const theme = readStackTheme(stackConfig) ?? DEFAULT_THEME;
    const font = keycloakFont(theme);
    const style: Record<string, string> = {
        '--radius': `${theme.radius ?? THEME_LIMITS.radius.default}rem`,
        '--font-size': `${theme.fontSize ?? THEME_LIMITS.fontSize.default}px`,
        '--tracking': theme.letterSpacing
            ? `${theme.letterSpacing}em`
            : 'normal',
        '--font-sans': font.stack,
    };

    return [
        font.imports,
        font.faces,
        `:root{color-scheme:light;${declarations({...themeColorVars(theme, 'light'), ...style})}}`,
        `@media (prefers-color-scheme: dark){:root{color-scheme:dark;${declarations(themeColorVars(theme, 'dark'))}}}`,
        PATTERNFLY_VARS,
        KEYCLOAK_RULES.trim(),
        logoCss(stackConfig, logoFallback),
    ]
        .filter(Boolean)
        .join('\n');
}

/**
 * The response of the route serving the stylesheet. Keycloak imports it by a
 * fixed URL, so it is only cached for a short while: the stack configuration
 * is refreshed every minute.
 */
export function keycloakThemeResponse(
    stackConfig: unknown,
    options: KeycloakThemeOptions = {}
): Response {
    return new Response(compileKeycloakThemeCss(stackConfig, options), {
        headers: {
            'Content-Type': 'text/css; charset=utf-8',
            'Cache-Control': 'public, max-age=300',
        },
    });
}
