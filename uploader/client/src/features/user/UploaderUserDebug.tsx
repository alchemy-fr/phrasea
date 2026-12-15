'use client';

import {DebugJson} from '@alchemy/core/auth/DebugJson';
import {useUploaderUser} from './useUploaderUser';

/** The uploader profile of the user (`GET /me`), in the "Debug user" dialog */
export function UploaderUserDebug() {
    const {data: me} = useUploaderUser();

    return <DebugJson value={me ?? null} testId="user-debug-uploader" />;
}
