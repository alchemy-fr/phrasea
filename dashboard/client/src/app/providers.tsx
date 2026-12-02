'use client';

import {PropsWithChildren, Suspense, useState} from 'react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip} from 'radix-ui';
import {ConfigProvider} from '@/lib/config/ConfigProvider';
import type {AppConfig} from '@/lib/config/types';
import {AuthProvider} from '@/lib/auth/AuthProvider';
import {I18nProvider} from '@/i18n/I18nProvider';
import type {LanguageCode} from '@/i18n/config';
import {FullPageLoader} from '@alchemy/ui/ui/loader';
import {SessionExpiredDialog} from '@/lib/auth/SessionExpiredDialog';
import {ThemeRoot} from '@alchemy/theme/ThemeRoot';
import {Toaster} from '@alchemy/ui/ui/toaster';
import {ModalProvider} from '@alchemy/ui/modals/ModalProvider';
import {MatomoTracker} from '@/lib/analytics/MatomoTracker';
import {SentryInit} from '@alchemy/core/monitoring/SentryInit';
import {SentryUser} from '@/lib/monitoring/SentryUser';

function createQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                refetchOnWindowFocus: false,
                retry: 1,
            },
        },
    });
}

type Props = PropsWithChildren<{
    config: AppConfig;
    language: LanguageCode;
    /** Of the Content Security Policy, for the inline scripts */
    nonce?: string;
}>;

export function Providers({config, language, nonce, children}: Props) {
    const [queryClient] = useState(createQueryClient);

    return (
        <ConfigProvider config={config}>
            <SentryInit
                sentry={config.sentry}
                appId={config.appId}
                appName="dashboard"
            />
            <I18nProvider language={language}>
                <ThemeRoot
                    meta={config.theme}
                    nonce={nonce}
                    cookieDomain={config.cookieDomain}
                >
                    <QueryClientProvider client={queryClient}>
                        <Suspense fallback={<FullPageLoader />}>
                            <AuthProvider>
                                <MatomoTracker />
                                <SentryUser />
                                <Tooltip.Provider delayDuration={300}>
                                    <ModalProvider>{children}</ModalProvider>
                                    <SessionExpiredDialog />
                                </Tooltip.Provider>
                            </AuthProvider>
                        </Suspense>
                        <Toaster />
                    </QueryClientProvider>
                </ThemeRoot>
            </I18nProvider>
        </ConfigProvider>
    );
}
