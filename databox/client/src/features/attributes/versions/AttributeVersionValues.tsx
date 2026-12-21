'use client';

import {useTranslation} from 'react-i18next';
import type {AttributeVersion} from '@/types/api';
import {cn} from '@alchemy/ui/utils/cn';

/**
 * The change of an attribute version: the values removed and added (as they
 * are stored), or the parts of a long text that changed.
 */
export function AttributeVersionValues({version}: {version: AttributeVersion}) {
    const {t} = useTranslation();

    if (version.textDiff) {
        return (
            <p
                className="max-h-48 overflow-y-auto rounded bg-muted/40 p-2 text-xs whitespace-pre-wrap break-words"
                data-testid="attribute-version-diff"
            >
                {version.textDiff.map((hunk, i) => (
                    <span
                        key={i}
                        className={cn(
                            hunk.op === 'removed' &&
                                'bg-destructive/10 text-destructive line-through',
                            hunk.op === 'added' && 'bg-success/15'
                        )}
                    >
                        {hunk.text}
                    </span>
                ))}
            </p>
        );
    }

    const removed = version.removed
        .map(v => v.value)
        .filter((v): v is string => v !== null);
    const empty = (
        <span className="text-muted-foreground italic">
            {t('asset.attribute_history.empty_value', 'Empty')}
        </span>
    );

    return (
        <div
            className="grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5 text-xs"
            data-testid="attribute-version-values"
        >
            <span className="text-muted-foreground">
                {t('asset.attribute_history.before', 'Before')}
            </span>
            <span className="break-words text-muted-foreground line-through decoration-muted-foreground/40">
                {removed.length ? removed.join(', ') : empty}
            </span>
            <span className="text-muted-foreground">
                {version.multiple
                    ? t('asset.attribute_history.added', 'Added')
                    : t('asset.attribute_history.after', 'After')}
            </span>
            <span className="break-words">
                {version.added.length ? version.added.join(', ') : empty}
            </span>
        </div>
    );
}
