/**
 * Runtime configuration of the client. It is resolved on the server at request
 * time from environment variables (see ./server.ts) and injected into the
 * client tree through the ConfigProvider, so the same Docker image can be
 * deployed against any stack.
 */
export type UploadConfig = {
    maxFileSize?: number;
    /** MIME type (may contain a wildcard) => list of allowed extensions */
    allowedTypes: Record<string, string[]>;
};

export type TicketingConfig = {
    /** `DATABOX_TICKETING_ENABLED`: shows the floating "report an issue" button */
    enabled: boolean;
};

import type {ClientThemeMeta} from '@alchemy/theme/customTheme';
import type {AnalyticsConfig} from '@alchemy/core/analytics/config';
import type {SentryClientConfig} from '@alchemy/core/monitoring/config';

export type AppConfig = {
    appId: string;
    appName: string;
    clientUrl: string;
    apiUrl: string;
    keycloak: {
        url: string;
        realm: string;
        clientId: string;
        /** Identity provider hint to skip the Keycloak IdP chooser */
        autoConnectIdP?: string;
    };
    dashboardUrl?: string;
    /** `DATABOX_DESKTOP_APP_URL`: where the desktop app is downloaded */
    desktopAppUrl?: string;
    displayServicesMenu: boolean;
    devMode: boolean;
    requestSignatureTtl?: number;
    realtime?: {
        host: string;
        key: string;
    };
    notifications: boolean;
    analytics: AnalyticsConfig;
    /** `SENTRY_DSN`: the browser errors are reported to Sentry */
    sentry?: SentryClientConfig;
    upload: UploadConfig;
    ticketing: TicketingConfig;
    /** The map layout of the results is only offered when a token is set */
    mapbox?: {
        token: string;
    };
    logo?: {
        src?: string;
        style?: string;
    };
    /**
     * The organisation theme compiled from the stack configuration
     * (`databox.theme`), when one is defined: its stylesheet is served with
     * the page, this is what the theme menu needs.
     */
    theme?: ClientThemeMeta;
    /**
     * `PHRASEA_COOKIE_DOMAIN`: the parent domain of the clients, on which the
     * theme and appearance chosen are shared; each app keeps its own without
     */
    cookieDomain?: string;
};
