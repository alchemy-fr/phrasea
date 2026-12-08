import {readStackTheme} from './compile';
import {
    ClientTheme,
    declarations,
    resolveThemeFontFamily,
    THEME_LIMITS,
    themeColorVars,
    themeFontFacesCss,
} from './customTheme';
import {findThemeFont, type ThemeFont, themeFonts} from './fonts';
import {presetCssVars} from './presetCss';
import {CUSTOM_THEME_ID, DEFAULT_THEME_ID, findPreset} from './presets';
import type {ThemeCookies} from './themeCookies';

/**
 * The stylesheet of the Keycloak pages of the `phrasea` theme, served by the
 * Dashboard client and imported by the Keycloak image (`KC_THEME_CSS_URL`):
 * the login pages (parent `keycloak`: PatternFly 4 `pf-c-*` components on top
 * of PatternFly 3 `login-pf` / `card-pf` leftovers) and the Account console
 * (parent `keycloak.v3`: React and PatternFly 5 `pf-v5-c-*`) take the look of
 * Databox and follow the organisation theme and logo of the stack
 * configuration, in light and dark.
 *
 * The theme and the appearance chosen in the clients are shared through
 * cookies of their parent domain (`PHRASEA_COOKIE_DOMAIN`, see
 * ./themeCookies.ts): when it covers the domain of Keycloak too, the browser
 * sends them with the request of this stylesheet, which then follows them.
 * Without them, the organisation theme applies, and the dark palette follows
 * `prefers-color-scheme` (on the Account console, Keycloak sets
 * `pf-v5-theme-dark` on `<html>` after the same query). The Google fonts
 * cannot go through Next here (it renames their families), they are imported
 * from Google.
 */

export type KeycloakThemeOptions = {
    /**
     * The image shown when the stack configuration defines no logo. A
     * relative URL resolves against the stylesheet, so against the client
     * serving it.
     */
    logoFallback?: string;
    /** The choices shared by the clients, read from the request cookies */
    shared?: ThemeCookies;
    /**
     * The text of styles/themes.css, where the palettes of the presets are
     * read: without it, a preset chosen in the clients is ignored.
     */
    themesCss?: string;
};

/** The font list of lib/js/ui/styles/base.css, for a theme without a font */
export const SYSTEM_FONT_STACK =
    "ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

const DEFAULT_THEME: ClientTheme = {name: 'Databox', default: true, colors: {}};

const DEFAULT_LOGO_HEIGHT = '48px';

const CSS_LENGTH_RE = /^\d+(\.\d+)?(px|rem|em)$/;

/** The custom properties of a preset that are its style, not its palette */
const STYLE_VARS = ['--radius', '--font-size', '--tracking', '--font-sans'];

/**
 * An appearance chosen in the clients wins over `pf-v5-theme-dark`, which the
 * Account console sets after the system appearance.
 */
const FORCED_ROOT = ':root,:root.pf-v5-theme-dark';

/**
 * Login pages: the PatternFly 4 global variables, which most components
 * derive their colors, font, sizes and radius from, mapped to the Databox
 * tokens.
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
 * Login pages: what does not go through those variables, the PatternFly 3
 * classes, the hard-coded colors of the `keycloak` theme, and the shape of the
 * Databox components (card, fields, buttons). `<html>` bears `login-pf`; the
 * rules come after the Keycloak stylesheets, so equal specificity is enough.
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

/**
 * Account console: the PatternFly 5 global variables mapped to the Databox
 * tokens. Declared on `:root`, they win over those of PatternFly
 * (`:where(:root)` and `:where(.pf-v5-theme-dark)`). PatternFly paints the
 * masthead and the sidebar dark and re-maps the `--light-*` / `--dark-*`
 * variants inside its components: here no surface stays inverted, so every
 * variant gets the color of the regular surfaces, and the few components drawn
 * on a colored background are set apart below.
 */
const ACCOUNT_VARS = `:root{
--pf-v5-global--primary-color--100:var(--primary);
--pf-v5-global--primary-color--200:color-mix(in srgb,var(--primary) 90%,var(--card));
--pf-v5-global--primary-color--300:var(--primary);
--pf-v5-global--primary-color--400:var(--primary-foreground);
--pf-v5-global--primary-color--light-100:var(--primary);
--pf-v5-global--primary-color--dark-100:var(--primary);
--pf-v5-global--active-color--100:var(--primary);
--pf-v5-global--active-color--200:color-mix(in srgb,var(--primary) 20%,var(--card));
--pf-v5-global--active-color--300:var(--primary);
--pf-v5-global--active-color--400:var(--primary);
--pf-v5-global--link--Color:var(--primary);
--pf-v5-global--link--Color--hover:color-mix(in srgb,var(--primary) 80%,var(--foreground));
--pf-v5-global--link--Color--light:var(--primary);
--pf-v5-global--link--Color--light--hover:color-mix(in srgb,var(--primary) 80%,var(--foreground));
--pf-v5-global--link--Color--dark:var(--primary);
--pf-v5-global--link--Color--dark--hover:color-mix(in srgb,var(--primary) 80%,var(--foreground));
--pf-v5-global--link--Color--visited:var(--primary);
--pf-v5-global--BackgroundColor--100:var(--card);
--pf-v5-global--BackgroundColor--150:color-mix(in srgb,var(--muted) 50%,var(--card));
--pf-v5-global--BackgroundColor--200:var(--muted);
--pf-v5-global--BackgroundColor--300:var(--popover);
--pf-v5-global--BackgroundColor--400:var(--background);
--pf-v5-global--BackgroundColor--light-100:var(--card);
--pf-v5-global--BackgroundColor--light-200:var(--muted);
--pf-v5-global--BackgroundColor--light-300:var(--background);
--pf-v5-global--BackgroundColor--dark-100:var(--card);
--pf-v5-global--BackgroundColor--dark-200:var(--accent);
--pf-v5-global--BackgroundColor--dark-300:var(--sidebar);
--pf-v5-global--BackgroundColor--dark-400:var(--accent);
--pf-v5-global--Color--100:var(--card-foreground);
--pf-v5-global--Color--200:var(--muted-foreground);
--pf-v5-global--Color--300:var(--card-foreground);
--pf-v5-global--Color--400:var(--muted-foreground);
--pf-v5-global--Color--light-100:var(--card-foreground);
--pf-v5-global--Color--light-200:var(--muted-foreground);
--pf-v5-global--Color--light-300:var(--border);
--pf-v5-global--Color--dark-100:var(--card-foreground);
--pf-v5-global--Color--dark-200:var(--muted-foreground);
--pf-v5-global--BorderColor--100:var(--border);
--pf-v5-global--BorderColor--200:var(--input);
--pf-v5-global--BorderColor--300:var(--border);
--pf-v5-global--BorderColor--400:var(--input);
--pf-v5-global--BorderColor--dark-100:var(--border);
--pf-v5-global--BorderColor--light-100:var(--border);
--pf-v5-global--danger-color--100:var(--destructive);
--pf-v5-global--danger-color--200:color-mix(in srgb,var(--destructive) 75%,var(--foreground));
--pf-v5-global--danger-color--300:color-mix(in srgb,var(--destructive) 50%,var(--foreground));
--pf-v5-global--success-color--100:var(--success);
--pf-v5-global--success-color--200:color-mix(in srgb,var(--success) 75%,var(--foreground));
--pf-v5-global--warning-color--100:var(--warning);
--pf-v5-global--warning-color--200:color-mix(in srgb,var(--warning) 60%,var(--foreground));
--pf-v5-global--info-color--100:var(--primary);
--pf-v5-global--info-color--200:color-mix(in srgb,var(--primary) 75%,var(--foreground));
--pf-v5-global--disabled-color--100:var(--muted-foreground);
--pf-v5-global--disabled-color--200:var(--muted);
--pf-v5-global--disabled-color--300:var(--muted);
--pf-v5-global--icon--Color--light:var(--muted-foreground);
--pf-v5-global--icon--Color--dark:var(--card-foreground);
--pf-v5-global--icon--Color--light--light:var(--muted-foreground);
--pf-v5-global--icon--Color--dark--light:var(--card-foreground);
--pf-v5-global--icon--Color--light--dark:var(--muted-foreground);
--pf-v5-global--icon--Color--dark--dark:var(--card-foreground);
--pf-v5-global--FontFamily--text:var(--font-sans);
--pf-v5-global--FontFamily--heading:var(--font-sans);
--pf-v5-global--FontFamily--text--vf:var(--font-sans);
--pf-v5-global--FontFamily--heading--vf:var(--font-sans);
--pf-v5-global--FontSize--xs:calc(var(--font-size)*0.786);
--pf-v5-global--FontSize--sm:calc(var(--font-size)*0.857);
--pf-v5-global--FontSize--md:var(--font-size);
--pf-v5-global--FontSize--lg:calc(var(--font-size)*1.143);
--pf-v5-global--FontSize--xl:calc(var(--font-size)*1.286);
--pf-v5-global--FontSize--2xl:calc(var(--font-size)*1.429);
--pf-v5-global--FontSize--3xl:calc(var(--font-size)*1.714);
--pf-v5-global--FontSize--4xl:calc(var(--font-size)*2.143);
--pf-v5-global--BorderRadius--sm:calc(var(--radius) - 2px);
--pf-v5-c-page--BackgroundColor:var(--background);
--pf-v5-c-page__sidebar--BackgroundColor:var(--sidebar);
--pf-v5-c-page__sidebar--BoxShadow:none;
--pf-v5-c-page__main-section--BackgroundColor:var(--background);
--pf-v5-c-page__main-section--m-light--BackgroundColor:var(--card);
--pf-v5-c-page__header--BackgroundColor:var(--card);
}`;

/**
 * Account console: the components that do not only go through the global
 * variables, shaped like those of Databox. The rules come after the
 * stylesheets of the console (`styles` of the theme), so equal specificity is
 * enough. The default avatar of the masthead paints its colors in inline
 * styles, which only `!important` overrides.
 */
const ACCOUNT_RULES = `
body[data-page-id=account]{background:var(--background);color:var(--foreground);letter-spacing:var(--tracking);-webkit-font-smoothing:antialiased}
body[data-page-id=account] ::selection{background:var(--selection)}
body[data-page-id=account] .keycloak__loading-container{background:var(--background);color:var(--foreground)}
.pf-v5-c-masthead{--pf-v5-c-masthead--BackgroundColor:var(--card);--pf-v5-c-masthead--item-border-color--base:var(--border);--pf-v5-c-masthead__main--before--BorderBottomColor:var(--border);--pf-v5-c-masthead--c-toolbar--BackgroundColor:transparent;--pf-v5-c-masthead--inset:8px;--pf-v5-c-masthead--m-display-inline__main--MinHeight:48px;--pf-v5-c-masthead--m-display-inline__content--MinHeight:48px;--pf-v5-c-masthead--m-display-stack__main--MinHeight:48px;--pf-v5-c-masthead__toggle--MarginLeft:0;--pf-v5-c-masthead__toggle--c-button--FontSize:16px;color:var(--card-foreground);border-bottom:1px solid var(--border)}
.pf-v5-c-masthead .pf-v5-c-toolbar{--pf-v5-c-toolbar--BackgroundColor:transparent;--pf-v5-c-toolbar--PaddingTop:0;--pf-v5-c-toolbar--PaddingBottom:0;--pf-v5-c-toolbar--spacer--base:8px}
.pf-v5-c-masthead__brand{padding:4px 8px;border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-masthead__brand:hover{background:var(--accent)}
.pf-v5-c-masthead__toggle .pf-v5-c-button,.pf-v5-c-masthead .pf-v5-c-menu-toggle.pf-m-plain{display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;padding:0;border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-masthead__toggle .pf-v5-c-button:hover,.pf-v5-c-masthead .pf-v5-c-menu-toggle.pf-m-plain:hover{background:var(--accent);color:var(--accent-foreground)}
.pf-v5-c-masthead .pf-v5-c-menu-toggle{--pf-v5-c-menu-toggle--PaddingTop:0;--pf-v5-c-menu-toggle--PaddingBottom:0;height:32px}
.pf-v5-c-button.pf-m-plain svg:not(.pf-v5-c-spinner),.pf-v5-c-menu-toggle.pf-m-plain>svg,.pf-v5-c-masthead .pf-v5-c-button__icon svg{width:16px;height:16px}
.pf-v5-c-menu-toggle__toggle-icon svg{width:12px;height:12px}
.pf-v5-c-masthead .pf-v5-c-avatar{width:32px;height:32px;border-radius:9999px;background:var(--accent);object-fit:cover}
.pf-v5-c-masthead svg.pf-v5-c-avatar>circle{fill:var(--accent)!important}
.pf-v5-c-masthead svg.pf-v5-c-avatar g>path:not([style*=opacity]){fill:var(--muted-foreground)!important}
.pf-v5-c-page__sidebar{color:var(--sidebar-foreground);border-inline-end:1px solid var(--border)}
.pf-v5-c-nav{--pf-v5-c-nav__link--Color:var(--sidebar-foreground);--pf-v5-c-nav__link--hover--Color:var(--accent-foreground);--pf-v5-c-nav__link--focus--Color:var(--accent-foreground);--pf-v5-c-nav__link--active--Color:var(--accent-foreground);--pf-v5-c-nav__link--m-current--Color:var(--accent-foreground);--pf-v5-c-nav__link--hover--BackgroundColor:var(--accent);--pf-v5-c-nav__link--focus--BackgroundColor:var(--accent);--pf-v5-c-nav__link--active--BackgroundColor:var(--accent);--pf-v5-c-nav__link--m-current--BackgroundColor:var(--accent);--pf-v5-c-nav__item--m-current--not--m-expanded__link--BackgroundColor:var(--accent);--pf-v5-c-nav__item--before--BorderColor:transparent;--pf-v5-c-nav__link--before--BorderColor:transparent;--pf-v5-c-nav__link--after--BorderColor:transparent;--pf-v5-c-nav__link--hover--after--BorderColor:transparent;--pf-v5-c-nav__link--focus--after--BorderColor:transparent;--pf-v5-c-nav__link--active--after--BorderColor:transparent;--pf-v5-c-nav__link--m-current--after--BorderColor:transparent;--pf-v5-c-nav__link--m-current--after--BorderLeftWidth:0;--pf-v5-c-nav__subnav__link--hover--after--BorderColor:transparent;--pf-v5-c-nav__subnav__link--focus--after--BorderColor:transparent;--pf-v5-c-nav__subnav__link--active--after--BorderColor:transparent;--pf-v5-c-nav__subnav__link--m-current--after--BorderColor:transparent;--pf-v5-c-nav__subnav__link--hover--after--BorderWidth:0;--pf-v5-c-nav__subnav__link--focus--after--BorderWidth:0;--pf-v5-c-nav__subnav__link--active--after--BorderWidth:0;--pf-v5-c-nav__subnav__link--m-current--after--BorderWidth:0;--pf-v5-c-nav__item--MarginTop:2px;--pf-v5-c-nav__link--PaddingTop:8px;--pf-v5-c-nav__link--PaddingRight:10px;--pf-v5-c-nav__link--PaddingBottom:8px;--pf-v5-c-nav__link--PaddingLeft:10px;--pf-v5-c-nav__subnav--PaddingLeft:12px;--pf-v5-c-nav__subnav--PaddingBottom:0;--pf-v5-c-nav__subnav__link--PaddingTop:8px;--pf-v5-c-nav__subnav__link--PaddingRight:10px;--pf-v5-c-nav__subnav__link--PaddingBottom:8px;--pf-v5-c-nav__subnav__link--PaddingLeft:10px;--pf-v5-c-nav__subnav__link--FontSize:var(--font-size);--pf-v5-c-nav__toggle--FontSize:16px;--pf-v5-c-nav__section-title--Color:var(--muted-foreground);--pf-v5-c-nav--c-divider--BackgroundColor:var(--border)}
.pf-v5-c-page__sidebar .pf-v5-c-nav__list{padding:8px}
.pf-v5-c-page__sidebar .pf-v5-c-nav__subnav .pf-v5-c-nav__list{padding:2px 0 0}
.pf-v5-c-page__sidebar .pf-v5-c-nav__link{border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-page__sidebar .pf-v5-c-nav__link::after{content:none}
.pf-v5-c-nav__link.pf-m-current,.pf-v5-c-nav__item.pf-m-current:not(.pf-m-expanded) .pf-v5-c-nav__link{font-weight:500}
.pf-v5-c-nav__toggle-icon{color:var(--muted-foreground)}
.pf-v5-c-jump-links{--pf-v5-c-jump-links__list--before--BorderColor:transparent;--pf-v5-c-jump-links__item--m-current__link--before--BorderColor:transparent;--pf-v5-c-jump-links--m-vertical__list--PaddingTop:0;--pf-v5-c-jump-links--m-vertical__list--PaddingBottom:0;--pf-v5-c-jump-links__link--PaddingTop:8px;--pf-v5-c-jump-links__link--PaddingRight:10px;--pf-v5-c-jump-links__link--PaddingBottom:8px;--pf-v5-c-jump-links__link--PaddingLeft:10px;--pf-v5-c-jump-links__list__list__link--PaddingTop:8px;--pf-v5-c-jump-links__list__list__link--PaddingBottom:8px;--pf-v5-c-jump-links__list__list__link--PaddingLeft:22px;--pf-v5-c-jump-links__link-text--Color:var(--foreground);--pf-v5-c-jump-links__link--hover__link-text--Color:var(--accent-foreground);--pf-v5-c-jump-links__link--focus__link-text--Color:var(--accent-foreground);--pf-v5-c-jump-links__item--m-current__link-text--Color:var(--accent-foreground);--pf-v5-c-jump-links__label--MarginBottom:8px}
.pf-v5-c-jump-links__item+.pf-v5-c-jump-links__item{margin-top:2px}
.pf-v5-c-jump-links__link{border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-jump-links__link:hover{background:var(--accent)}
.pf-v5-c-jump-links__item.pf-m-current>.pf-v5-c-jump-links__link{background:var(--accent);font-weight:500}
.pf-v5-c-jump-links__label{color:var(--muted-foreground);font-size:calc(var(--font-size)*0.857)}
.pf-v5-c-card{--pf-v5-c-card--BackgroundColor:var(--card);--pf-v5-c-card--BoxShadow:0 1px 2px rgb(0 0 0 / 0.05);color:var(--card-foreground);border:1px solid var(--border);border-radius:calc(var(--radius) + 4px)}
.pf-v5-c-data-list{--pf-v5-c-data-list__item--BackgroundColor:var(--card);--pf-v5-c-data-list--BorderTopColor:var(--border);--pf-v5-c-data-list--sm--BorderTopColor:var(--border);--pf-v5-c-data-list__item--BorderBottomColor:var(--border);--pf-v5-c-data-list__item--sm--BorderBottomColor:var(--border)}
.pf-v5-c-table{--pf-v5-c-table--BackgroundColor:var(--card);--pf-v5-c-table--BorderColor:var(--border);--pf-v5-c-table--cell--Color:var(--card-foreground)}
.pf-v5-c-button{--pf-v5-c-button--BorderRadius:calc(var(--radius) - 2px);--pf-v5-c-button--after--BorderRadius:calc(var(--radius) - 2px);--pf-v5-c-button--FontWeight:500;--pf-v5-c-button--m-primary--BackgroundColor:var(--primary);--pf-v5-c-button--m-primary--Color:var(--primary-foreground);--pf-v5-c-button--m-primary--hover--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card));--pf-v5-c-button--m-primary--hover--Color:var(--primary-foreground);--pf-v5-c-button--m-primary--focus--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card));--pf-v5-c-button--m-primary--focus--Color:var(--primary-foreground);--pf-v5-c-button--m-primary--active--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card));--pf-v5-c-button--m-primary--active--Color:var(--primary-foreground);--pf-v5-c-button--m-secondary--BackgroundColor:var(--secondary);--pf-v5-c-button--m-secondary--Color:var(--secondary-foreground);--pf-v5-c-button--m-secondary--after--BorderColor:transparent;--pf-v5-c-button--m-secondary--hover--BackgroundColor:color-mix(in srgb,var(--secondary) 80%,var(--card));--pf-v5-c-button--m-secondary--hover--Color:var(--secondary-foreground);--pf-v5-c-button--m-secondary--hover--after--BorderColor:transparent;--pf-v5-c-button--m-secondary--focus--BackgroundColor:color-mix(in srgb,var(--secondary) 80%,var(--card));--pf-v5-c-button--m-secondary--focus--Color:var(--secondary-foreground);--pf-v5-c-button--m-secondary--focus--after--BorderColor:transparent;--pf-v5-c-button--m-secondary--active--BackgroundColor:color-mix(in srgb,var(--secondary) 80%,var(--card));--pf-v5-c-button--m-secondary--active--Color:var(--secondary-foreground);--pf-v5-c-button--m-secondary--active--after--BorderColor:transparent;--pf-v5-c-button--m-danger--BackgroundColor:var(--destructive);--pf-v5-c-button--m-danger--Color:var(--destructive-foreground);--pf-v5-c-button--m-danger--hover--BackgroundColor:color-mix(in srgb,var(--destructive) 90%,var(--card));--pf-v5-c-button--m-danger--hover--Color:var(--destructive-foreground);--pf-v5-c-button--m-danger--focus--BackgroundColor:color-mix(in srgb,var(--destructive) 90%,var(--card));--pf-v5-c-button--m-danger--focus--Color:var(--destructive-foreground);--pf-v5-c-button--m-danger--active--BackgroundColor:color-mix(in srgb,var(--destructive) 90%,var(--card));--pf-v5-c-button--m-danger--active--Color:var(--destructive-foreground);--pf-v5-c-button--m-link--Color:var(--primary);--pf-v5-c-button--m-link--hover--Color:color-mix(in srgb,var(--primary) 80%,var(--foreground));--pf-v5-c-button--m-plain--Color:var(--muted-foreground);--pf-v5-c-button--m-plain--hover--Color:var(--foreground);--pf-v5-c-button--disabled--BackgroundColor:var(--muted);--pf-v5-c-button--disabled--Color:var(--muted-foreground)}
.pf-v5-c-button:focus-visible,.pf-v5-c-menu-toggle:focus-visible,.pf-v5-c-menu-toggle.pf-m-typeahead:focus-within,.pf-v5-c-masthead__brand:focus-visible{outline:none;box-shadow:0 0 0 2px color-mix(in srgb,var(--ring) 60%,transparent)}
.pf-v5-c-menu-toggle{--pf-v5-c-menu-toggle--BorderRadius:calc(var(--radius) - 2px);--pf-v5-c-menu-toggle--before--BorderTopColor:var(--input);--pf-v5-c-menu-toggle--before--BorderRightColor:var(--input);--pf-v5-c-menu-toggle--before--BorderLeftColor:var(--input);--pf-v5-c-menu-toggle--after--BorderBottomColor:var(--input);--pf-v5-c-menu-toggle--hover--after--BorderBottomWidth:1px;--pf-v5-c-menu-toggle--hover--after--BorderBottomColor:var(--input);--pf-v5-c-menu-toggle--focus--after--BorderBottomWidth:1px;--pf-v5-c-menu-toggle--focus--after--BorderBottomColor:var(--input);--pf-v5-c-menu-toggle--active--after--BorderBottomWidth:1px;--pf-v5-c-menu-toggle--active--after--BorderBottomColor:var(--input);--pf-v5-c-menu-toggle--m-expanded--after--BorderBottomWidth:1px;--pf-v5-c-menu-toggle--m-expanded--after--BorderBottomColor:var(--input);--pf-v5-c-menu-toggle--m-primary--Color:var(--primary-foreground);--pf-v5-c-menu-toggle--m-primary--BackgroundColor:var(--primary);--pf-v5-c-menu-toggle--m-primary--hover--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card));--pf-v5-c-menu-toggle--m-primary--focus--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card));--pf-v5-c-menu-toggle--m-primary--active--BackgroundColor:color-mix(in srgb,var(--primary) 90%,var(--card))}
.pf-v5-c-form-control{--pf-v5-c-form-control--BackgroundColor:var(--background);--pf-v5-c-form-control--Color:var(--foreground);--pf-v5-c-form-control--before--BorderTopColor:var(--input);--pf-v5-c-form-control--before--BorderRightColor:var(--input);--pf-v5-c-form-control--before--BorderLeftColor:var(--input);--pf-v5-c-form-control--after--BorderBottomColor:var(--input);--pf-v5-c-form-control--hover--after--BorderBottomColor:var(--input);--pf-v5-c-form-control--focus--after--BorderBottomWidth:1px;--pf-v5-c-form-control--focus--after--BorderBottomColor:var(--input);--pf-v5-c-form-control--m-expanded--after--BorderBottomWidth:1px;--pf-v5-c-form-control--m-expanded--after--BorderBottomColor:var(--input);--pf-v5-c-form-control--m-placeholder--Color:var(--muted-foreground);--pf-v5-c-form-control--m-disabled--BackgroundColor:var(--muted);--pf-v5-c-form-control--m-disabled--Color:var(--muted-foreground);border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-form-control::before,.pf-v5-c-form-control::after{border-radius:inherit}
.pf-v5-c-form-control:focus-within{box-shadow:0 0 0 2px color-mix(in srgb,var(--ring) 60%,transparent)}
.pf-v5-c-form-control>:is(input,select,textarea):is(:focus,:focus-visible),.pf-v5-c-text-input-group__text-input:is(:focus,:focus-visible){outline:none}
.pf-v5-c-text-input-group{--pf-v5-c-text-input-group--hover__text--after--BorderBottomColor:var(--input);--pf-v5-c-text-input-group__text--focus-within--after--BorderBottomWidth:1px;--pf-v5-c-text-input-group__text--focus-within--after--BorderBottomColor:var(--input)}
.pf-v5-c-menu{--pf-v5-c-menu--BackgroundColor:var(--popover);--pf-v5-c-menu--BoxShadow:0 4px 16px rgb(0 0 0 / 0.1);--pf-v5-c-menu__list-item--Color:var(--popover-foreground);--pf-v5-c-menu__list-item--hover--BackgroundColor:var(--accent);--pf-v5-c-menu__list-item--focus-within--BackgroundColor:var(--accent);color:var(--popover-foreground);border:1px solid var(--border);border-radius:calc(var(--radius) - 2px)}
.pf-v5-c-alert{--pf-v5-c-alert--BackgroundColor:var(--popover);--pf-v5-c-alert--BoxShadow:0 4px 16px rgb(0 0 0 / 0.1);--pf-v5-c-alert--m-inline--m-danger--BackgroundColor:color-mix(in srgb,var(--destructive) 8%,var(--card));--pf-v5-c-alert--m-inline--m-warning--BackgroundColor:color-mix(in srgb,var(--warning) 10%,var(--card));--pf-v5-c-alert--m-inline--m-success--BackgroundColor:color-mix(in srgb,var(--success) 8%,var(--card));--pf-v5-c-alert--m-inline--m-info--BackgroundColor:color-mix(in srgb,var(--primary) 6%,var(--card));--pf-v5-c-alert--m-inline--m-custom--BackgroundColor:var(--card);color:var(--popover-foreground);border:1px solid var(--border);border-radius:var(--radius)}
.pf-v5-c-modal-box{--pf-v5-c-modal-box--BackgroundColor:var(--card);color:var(--card-foreground);border:1px solid var(--border);border-radius:calc(var(--radius) + 4px)}
.pf-v5-c-popover{--pf-v5-c-popover__content--BackgroundColor:var(--popover);--pf-v5-c-popover__arrow--BackgroundColor:var(--popover);color:var(--popover-foreground)}
.pf-v5-c-tooltip{--pf-v5-c-tooltip__content--BackgroundColor:var(--popover);--pf-v5-c-tooltip__content--Color:var(--popover-foreground);--pf-v5-c-tooltip__arrow--BackgroundColor:var(--popover)}
.pf-v5-c-chip{--pf-v5-c-chip--BackgroundColor:var(--secondary);--pf-v5-c-chip__text--Color:var(--secondary-foreground);--pf-v5-c-chip--before--BorderColor:transparent}
.pf-v5-c-badge{--pf-v5-c-badge--m-read--BackgroundColor:var(--secondary);--pf-v5-c-badge--m-read--Color:var(--secondary-foreground);--pf-v5-c-badge--m-unread--BackgroundColor:var(--primary);--pf-v5-c-badge--m-unread--Color:var(--primary-foreground)}
.pf-v5-c-label{--pf-v5-c-label--BackgroundColor:var(--secondary);--pf-v5-c-label--Color:var(--secondary-foreground)}`;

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
 * fallback: above the realm name (`displayNameHtml`) on the login pages, in
 * place of the Keycloak logo in the masthead of the Account console.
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

    const url = cssUrl(src);

    return [
        `#kc-header-wrapper::before{content:"";display:block;height:${height};max-width:100%;margin:0 auto 16px;background:${url} center/contain no-repeat}`,
        `.pf-v5-c-masthead__brand img{content:${url};height:min(${height},32px);width:auto;max-width:240px}`,
    ].join('\n');
}

type KeycloakFont = {
    /** `@import` of a Google font: must open the stylesheet */
    imports: string;
    /** `@font-face` rules of an uploaded font */
    faces: string;
    stack: string;
    /** The custom properties of the Google fonts the stack refers to */
    vars?: Record<string, string>;
};

function googleFontImport(font: ThemeFont): string {
    const query = `family=${encodeURIComponent(font.id)}:wght@400;500;600;700&display=swap`;

    return `@import url("https://fonts.googleapis.com/css2?${query}");`;
}

function keycloakFont(theme: ClientTheme): KeycloakFont {
    const family = theme.fontFamily?.trim();
    const uploaded = theme.fonts?.filter(f => f.family === family) ?? [];
    const builtIn = uploaded.length === 0 ? findThemeFont(family) : undefined;
    if (builtIn) {
        return {
            imports: googleFontImport(builtIn),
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
 * The font list of a preset (`var(--font-…)` of a Google font, then the
 * closest system fonts): the custom properties Next defines on the clients
 * are defined here with the family imported from Google.
 */
function presetFont(stack: string): KeycloakFont {
    const fonts = themeFonts.filter(f => stack.includes(`var(${f.cssVar})`));

    return {
        imports: fonts.map(googleFontImport).join('\n'),
        faces: '',
        stack,
        vars: Object.fromEntries(fonts.map(f => [f.cssVar, `'${f.id}'`])),
    };
}

type KeycloakPalette = {
    light: Record<string, string>;
    dark: Record<string, string>;
    /** Radius, sizes and font: the same in both appearances */
    style: Record<string, string>;
    font: KeycloakFont;
};

function themePalette(theme: ClientTheme): KeycloakPalette {
    const font = keycloakFont(theme);

    return {
        light: themeColorVars(theme, 'light'),
        dark: themeColorVars(theme, 'dark'),
        style: {
            '--radius': `${theme.radius ?? THEME_LIMITS.radius.default}rem`,
            '--font-size': `${theme.fontSize ?? THEME_LIMITS.fontSize.default}px`,
            '--tracking': theme.letterSpacing
                ? `${theme.letterSpacing}em`
                : 'normal',
            '--font-sans': font.stack,
        },
        font,
    };
}

/**
 * A preset of styles/themes.css, on top of the base palettes for anything it
 * would not declare. Null when the stylesheet lacks one of its blocks.
 */
function presetPalette(themesCss: string, id: string): KeycloakPalette | null {
    const light = presetCssVars(themesCss, id, 'light');
    const dark = presetCssVars(themesCss, id, 'dark');
    if (!light || !dark) {
        return null;
    }
    const palette = themePalette(DEFAULT_THEME);
    for (const [name, value] of Object.entries(light)) {
        if (STYLE_VARS.includes(name)) {
            palette.style[name] = value;
        } else {
            palette.light[name] = value;
        }
    }
    for (const [name, value] of Object.entries(dark)) {
        if (!STYLE_VARS.includes(name)) {
            palette.dark[name] = value;
        }
    }
    palette.font = presetFont(palette.style['--font-sans']);

    return palette;
}

/**
 * The theme chosen in the clients: the base palette for `default`, a preset
 * by its id; else (`custom`, no choice, or a preset this stylesheet cannot
 * read) the organisation theme as soon as there is one (whether it is the
 * default theme of the clients or not), else the base palette.
 */
function sharedPalette(
    stackConfig: unknown,
    theme: string | undefined,
    themesCss: string | undefined
): KeycloakPalette {
    if (theme === DEFAULT_THEME_ID) {
        return themePalette(DEFAULT_THEME);
    }
    if (theme && theme !== CUSTOM_THEME_ID && findPreset(theme) && themesCss) {
        const preset = presetPalette(themesCss, theme);
        if (preset) {
            return preset;
        }
    }

    return themePalette(readStackTheme(stackConfig) ?? DEFAULT_THEME);
}

/**
 * The palette on `:root`: the one of the appearance chosen in the clients,
 * else the light one with the dark one after the system appearance.
 */
function paletteCss(
    {light, dark, style, font}: KeycloakPalette,
    appearance: string | undefined
): string[] {
    const fixed = {...style, ...font.vars};
    if (appearance === 'light' || appearance === 'dark') {
        const colors = appearance === 'dark' ? dark : light;

        return [
            `${FORCED_ROOT}{color-scheme:${appearance};${declarations({...colors, ...fixed})}}`,
        ];
    }

    return [
        `:root{color-scheme:light;${declarations({...light, ...fixed})}}`,
        `@media (prefers-color-scheme: dark){:root{color-scheme:dark;${declarations(dark)}}}`,
    ];
}

/**
 * The stylesheet of the Keycloak login pages and Account console: the theme
 * and the appearance chosen in the clients (`shared`), else the organisation
 * theme of the stack configuration as soon as there is one, else the base
 * Databox palette, after the system appearance.
 */
export function compileKeycloakThemeCss(
    stackConfig: unknown,
    {logoFallback, shared = {}, themesCss}: KeycloakThemeOptions = {}
): string {
    const palette = sharedPalette(stackConfig, shared.theme, themesCss);

    return [
        palette.font.imports,
        palette.font.faces,
        ...paletteCss(palette, shared.appearance),
        PATTERNFLY_VARS,
        KEYCLOAK_RULES.trim(),
        ACCOUNT_VARS,
        ACCOUNT_RULES.trim(),
        logoCss(stackConfig, logoFallback),
    ]
        .filter(Boolean)
        .join('\n');
}

/**
 * The response of the route serving the stylesheet. Keycloak imports it by a
 * fixed URL, and it depends on the cookies of the browser (the choices of the
 * user) and on the stack configuration (refreshed every minute): the browser
 * checks it again on each page, and no shared cache keeps it.
 */
export function keycloakThemeResponse(
    stackConfig: unknown,
    options: KeycloakThemeOptions = {}
): Response {
    return new Response(compileKeycloakThemeCss(stackConfig, options), {
        headers: {
            'Content-Type': 'text/css; charset=utf-8',
            'Cache-Control': 'private, no-cache',
            'Vary': 'Cookie',
        },
    });
}
