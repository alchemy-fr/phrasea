'use client';

import {useTranslation} from 'react-i18next';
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
            <pre
                data-testid="user-debug-databox"
                className="max-h-[40vh] overflow-auto rounded-md bg-muted p-3 text-xs"
            >
                {JSON.stringify({impersonating, user, realUser}, null, 2)}
            </pre>
        </div>
    );
}
