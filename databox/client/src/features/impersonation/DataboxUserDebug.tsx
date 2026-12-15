'use client';

import {useTranslation} from 'react-i18next';
import {DebugJson} from '@alchemy/core/auth/DebugJson';
import {useAuth} from '@/lib/auth/AuthProvider';

/** The impersonation state of the user, in the "Debug user" dialog */
export function DataboxUserDebug() {
    const {t} = useTranslation();
    const {impersonating, user, realUser} = useAuth();

    return (
        <div className="flex flex-col gap-2">
            {impersonating ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'user.debug.impersonation',
                        'While you browse as another user, these tokens remain yours: the API receives the other user in the X-Impersonate-User header.'
                    )}
                </p>
            ) : null}
            <DebugJson
                value={{impersonating, user, realUser}}
                testId="user-debug-databox"
            />
        </div>
    );
}
