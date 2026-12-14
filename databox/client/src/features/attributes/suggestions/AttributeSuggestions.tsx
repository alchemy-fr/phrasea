'use client';

import {useMemo, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {CheckIcon, SparklesIcon, XIcon} from 'lucide-react';
import {toast} from 'sonner';
import type {Asset, Attribute, AttributeDefinitionOrBuiltIn} from '@/types/api';
import {
    getAttributeSuggestions,
    reviewAssetSuggestions,
    reviewAttribute,
    type AttributeReviewDecision,
} from '@/lib/api/assets';
import {
    AccordionContent,
    AccordionItem,
    AccordionTrigger,
    Badge,
} from '@alchemy/ui/ui/misc';
import {Button} from '@alchemy/ui/ui/button';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {useChannelEvent} from '@/lib/realtime/RealtimeProvider';
import {fileChannel} from '@/lib/realtime/channels';
import {useDefinitionsById} from '@/features/attributes/definitionsStore';
import {AttributeValue} from '@/features/attributes/AttributeValue';
import {NO_LOCALE} from '@/lib/utils/locale';
import {getSourceFile} from '@/features/assets/assetFiles';

/** The integration writing suggestions (pushes `integration:<name>` when done) */
const AI_DESCRIBER = 'ai.describer';

export const attributeSuggestionsQueryKey = (assetId: string) => [
    'attribute-suggestions',
    assetId,
];

type Group = {
    definition: AttributeDefinitionOrBuiltIn;
    suggestions: Attribute[];
};

/**
 * Section of the asset side panel listing the suggestions of the AI waiting
 * for a review, to the editors of the attributes of the asset: each one is
 * accepted (it becomes a value of the asset) or declined (it is not suggested
 * again). Hidden when there is none.
 */
export function AttributeSuggestions({asset}: {asset: Asset}) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    const canReview = !!asset.capabilities?.editAttributes;
    const queryKey = attributeSuggestionsQueryKey(asset.id);
    const [pending, setPending] = useState<string>();
    const sourceFileId = getSourceFile(asset)?.id;

    const {data: suggestions = []} = useQuery({
        queryKey,
        queryFn: () => getAttributeSuggestions(asset.id),
        enabled: canReview,
    });

    const refresh = () =>
        Promise.all([
            queryClient.invalidateQueries({queryKey}),
            queryClient.invalidateQueries({queryKey: ['asset-view', asset.id]}),
        ]);

    useChannelEvent(
        sourceFileId ? fileChannel(sourceFileId) : undefined,
        `integration:${AI_DESCRIBER}`,
        () => void queryClient.invalidateQueries({queryKey}),
        canReview
    );

    const definitionIds = useMemo(
        () => [...new Set(suggestions.map(s => s.definition.id))],
        [suggestions]
    );
    const definitions = useDefinitionsById({
        ids: definitionIds,
        includeBuiltIn: false,
    });

    const groups = useMemo(() => {
        const byDefinition = new Map<string, Group>();
        for (const s of suggestions) {
            const group = byDefinition.get(s.definition.id) ?? {
                definition: (definitions[s.definition.id] ??
                    s.definition) as AttributeDefinitionOrBuiltIn,
                suggestions: [],
            };
            group.suggestions.push(s);
            byDefinition.set(s.definition.id, group);
        }

        return [...byDefinition.values()];
    }, [suggestions, definitions]);

    if (!canReview || suggestions.length === 0) {
        return null;
    }

    const review = async (
        decision: AttributeReviewDecision,
        ids: string[] | undefined,
        key: string
    ) => {
        const previous = queryClient.getQueryData<Attribute[]>(queryKey);
        queryClient.setQueryData<Attribute[]>(queryKey, current =>
            ids ? current?.filter(s => !ids.includes(s.id)) : []
        );
        setPending(key);
        try {
            if (ids?.length === 1) {
                await reviewAttribute(ids[0], decision);
            } else {
                await reviewAssetSuggestions(asset.id, decision, ids);
            }
            toast.success(
                decision === 'accept'
                    ? t('attribute_suggestions.accepted', 'Suggestion accepted')
                    : t('attribute_suggestions.declined', 'Suggestion declined')
            );
        } catch (e: any) {
            queryClient.setQueryData(queryKey, previous);
            toast.error(
                e?.message ??
                    t(
                        'attribute_suggestions.error',
                        'The suggestion could not be reviewed'
                    )
            );
        } finally {
            setPending(undefined);
            await refresh();
        }
    };

    return (
        <AccordionItem value="suggestions" data-testid="attribute-suggestions">
            <AccordionTrigger>
                <span className="inline-flex items-center gap-2">
                    <SparklesIcon className="size-4" />
                    {t('attribute_suggestions.title', 'AI suggestions')}
                    <Badge variant="muted">{suggestions.length}</Badge>
                </span>
            </AccordionTrigger>
            <AccordionContent>
                <div className="mb-3 flex flex-wrap gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        loading={pending === 'all:accept'}
                        disabled={!!pending}
                        onClick={() =>
                            review('accept', undefined, 'all:accept')
                        }
                    >
                        <CheckIcon />
                        {t('attribute_suggestions.accept_all', 'Accept all')}
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        loading={pending === 'all:decline'}
                        disabled={!!pending}
                        onClick={() =>
                            review('decline', undefined, 'all:decline')
                        }
                    >
                        <XIcon />
                        {t('attribute_suggestions.decline_all', 'Decline all')}
                    </Button>
                </div>
                <dl className="space-y-3">
                    {groups.map(({definition, suggestions}) => (
                        <div key={definition.id}>
                            <dt className="text-xs font-medium text-muted-foreground">
                                {definition.displayName ?? definition.name}
                            </dt>
                            {suggestions.map(s => (
                                <dd
                                    key={s.id}
                                    className="flex items-start gap-2 py-1"
                                    data-testid="attribute-suggestion"
                                >
                                    <div className="min-w-0 flex-1 text-sm">
                                        <AttributeValue
                                            definition={definition}
                                            attribute={s}
                                        />
                                    </div>
                                    {s.locale && s.locale !== NO_LOCALE ? (
                                        <Badge variant="outline">
                                            {s.locale}
                                        </Badge>
                                    ) : null}
                                    <Tooltip
                                        content={[
                                            s.originVendor,
                                            s.originVendorContext,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    >
                                        <Badge variant="secondary">
                                            {t(
                                                'attribute_suggestions.ai',
                                                'AI'
                                            )}
                                        </Badge>
                                    </Tooltip>
                                    <Button
                                        size="icon-xs"
                                        variant="ghost"
                                        disabled={!!pending}
                                        aria-label={t(
                                            'attribute_suggestions.accept',
                                            'Accept'
                                        )}
                                        title={t(
                                            'attribute_suggestions.accept',
                                            'Accept'
                                        )}
                                        onClick={() =>
                                            review('accept', [s.id], s.id)
                                        }
                                    >
                                        <CheckIcon />
                                    </Button>
                                    <Button
                                        size="icon-xs"
                                        variant="ghost"
                                        disabled={!!pending}
                                        aria-label={t(
                                            'attribute_suggestions.decline',
                                            'Decline'
                                        )}
                                        title={t(
                                            'attribute_suggestions.decline',
                                            'Decline'
                                        )}
                                        onClick={() =>
                                            review('decline', [s.id], s.id)
                                        }
                                    >
                                        <XIcon />
                                    </Button>
                                </dd>
                            ))}
                        </div>
                    ))}
                </dl>
            </AccordionContent>
        </AccordionItem>
    );
}
