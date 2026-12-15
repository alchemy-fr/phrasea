'use client';

import {useUploaderUser} from './useUploaderUser';

/** The uploader profile of the user (`GET /me`), in the "Debug user" dialog */
export function UploaderUserDebug() {
    const {data: me} = useUploaderUser();

    return (
        <pre
            data-testid="user-debug-uploader"
            className="max-h-[40vh] overflow-auto rounded-md bg-muted p-3 text-xs"
        >
            {JSON.stringify(me ?? null, null, 2)}
        </pre>
    );
}
