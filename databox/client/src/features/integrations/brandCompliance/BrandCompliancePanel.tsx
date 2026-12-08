'use client';

import {useMemo, useState} from 'react';
import {useTranslation} from 'react-i18next';
import {useQueryClient} from '@tanstack/react-query';
import {
    CircleCheckIcon,
    CircleMinusIcon,
    CircleXIcon,
    ShieldCheckIcon,
    Trash2Icon,
} from 'lucide-react';
import {toast} from 'sonner';
import type {
    ApiFile,
    Asset,
    IntegrationData,
    WorkspaceIntegration,
} from '@/types/api';
import {
    IntegrationObjectType,
    runIntegrationAction,
} from '@/lib/api/integrations';
import {useIntegrationData} from '../useIntegrationData';
import {Button} from '@alchemy/ui/ui/button';
import {Badge} from '@alchemy/ui/ui/misc';
import {InlineLoader} from '@alchemy/ui/ui/loader';
import {useChannelEvent} from '@/lib/realtime/RealtimeProvider';
import {fileChannel} from '@/lib/realtime/channels';
import {formatDateTime} from '@/lib/utils/format';
import {cn} from '@alchemy/ui/utils/cn';

export const brandCompliance = 'ai.brand_compliance';

const reportName = 'report';

type Verdict = 'compliant' | 'non_compliant' | 'not_applicable';
type RuleVerdict = 'pass' | 'fail' | 'not_applicable';

export type BrandComplianceRule = {
    name: string;
    weight: number;
    blocking: boolean;
    verdict: RuleVerdict;
    explanation: string;
};

export type BrandComplianceReport = {
    score: number | null;
    verdict: Verdict;
    threshold: number;
    checkedAt: string;
    model: string;
    rules: BrandComplianceRule[];
    references?: string[];
};

const ruleOrder: Record<RuleVerdict, number> = {
    fail: 0,
    pass: 1,
    not_applicable: 2,
};

export function parseReport(
    items: IntegrationData[]
): BrandComplianceReport | undefined {
    const item = items.find(d => d.name === reportName);
    if (!item) {
        return;
    }
    try {
        const report = (
            typeof item.value === 'string' ? JSON.parse(item.value) : item.value
        ) as BrandComplianceReport;

        return Array.isArray(report?.rules) ? report : undefined;
    } catch {
        return;
    }
}

/**
 * The failed rules first (the blocking ones leading), then the passed ones,
 * then the ones that do not apply to the asset.
 */
export function sortRules(rules: BrandComplianceRule[]): BrandComplianceRule[] {
    return rules
        .map((rule, index) => ({rule, index}))
        .sort(
            (a, b) =>
                (ruleOrder[a.rule.verdict] ?? 3) -
                    (ruleOrder[b.rule.verdict] ?? 3) ||
                Number(b.rule.blocking) - Number(a.rule.blocking) ||
                a.index - b.index
        )
        .map(({rule}) => rule);
}

/**
 * Brand compliance panel: the score and the verdict of the last check of the
 * file, then the verdict of each rule with the explanation of the model.
 */
export function BrandCompliancePanel({
    integration,
    asset,
    file,
}: {
    integration: WorkspaceIntegration;
    asset: Asset;
    file: ApiFile;
}) {
    const {t, i18n} = useTranslation();
    const queryClient = useQueryClient();
    const [running, setRunning] = useState<string>();
    const queryKey = ['integration-data', integration.id, file.id];

    const data = useIntegrationData(integration.id, {
        type: IntegrationObjectType.File,
        id: file.id,
    });

    useChannelEvent(
        fileChannel(file.id),
        `integration:${integration.integration}`,
        () => void queryClient.invalidateQueries({queryKey})
    );

    const report = useMemo(() => parseReport(data.items), [data.items]);
    const rules = useMemo(
        () => (report ? sortRules(report.rules) : []),
        [report]
    );
    const canInteract = integration.capabilities?.interact !== false;

    const run = async (action: 'analyze' | 'delete') => {
        setRunning(action);
        try {
            await runIntegrationAction(integration.id, action, {
                fileId: file.id,
                assetId: asset.id,
            });
            if (action === 'analyze') {
                toast.success(
                    t('brand_compliance.check_started', 'Check started')
                );
            }
            void queryClient.invalidateQueries({queryKey});
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setRunning(undefined);
        }
    };

    const verdictLabels: Record<Verdict, string> = {
        compliant: t('brand_compliance.verdict.compliant', 'Compliant'),
        non_compliant: t(
            'brand_compliance.verdict.non_compliant',
            'Non-compliant'
        ),
        not_applicable: t(
            'brand_compliance.verdict.not_applicable',
            'Not applicable'
        ),
    };
    const ruleLabels: Record<RuleVerdict, string> = {
        pass: t('brand_compliance.rule.pass', 'Passed'),
        fail: t('brand_compliance.rule.fail', 'Failed'),
        not_applicable: t(
            'brand_compliance.rule.not_applicable',
            'Not applicable'
        ),
    };

    return (
        <div className="space-y-3 text-sm">
            {canInteract ? (
                <div className="flex flex-wrap gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => run('analyze')}
                        loading={running === 'analyze'}
                    >
                        <ShieldCheckIcon />{' '}
                        {report
                            ? t('brand_compliance.recheck', 'Check again')
                            : t('brand_compliance.check', 'Check')}
                    </Button>
                    {report ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => run('delete')}
                            loading={running === 'delete'}
                        >
                            <Trash2Icon /> {t('common.delete', 'Delete')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {data.isLoading ? <InlineLoader /> : null}
            {report ? (
                <div
                    className="space-y-2"
                    data-testid="brand-compliance-report"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <span
                            className="text-2xl font-semibold tabular-nums"
                            data-testid="brand-compliance-score"
                        >
                            {report.score ?? '–'}
                            <span className="text-sm font-normal text-muted-foreground">
                                /100
                            </span>
                        </span>
                        <Badge
                            variant={
                                report.verdict === 'compliant'
                                    ? 'success'
                                    : report.verdict === 'non_compliant'
                                      ? 'destructive'
                                      : 'muted'
                            }
                            data-testid="brand-compliance-verdict"
                        >
                            {verdictLabels[report.verdict] ?? report.verdict}
                        </Badge>
                        <span className="text-xs text-muted-foreground">
                            {t(
                                'brand_compliance.threshold',
                                'Pass threshold: {{threshold}}',
                                {threshold: report.threshold}
                            )}
                        </span>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'brand_compliance.checked_at',
                            'Checked on {{date}} with {{model}}',
                            {
                                date: formatDateTime(
                                    report.checkedAt,
                                    'medium',
                                    i18n.language
                                ),
                                model: report.model,
                            }
                        )}
                    </p>
                    <ul className="max-h-96 space-y-1 overflow-y-auto">
                        {rules.map(rule => (
                            <li
                                key={rule.name}
                                data-testid="brand-compliance-rule"
                                className={cn(
                                    'flex items-start gap-2 rounded px-2 py-1 text-xs',
                                    rule.verdict === 'fail'
                                        ? 'bg-destructive/10'
                                        : 'bg-muted/50'
                                )}
                            >
                                <RuleIcon
                                    verdict={rule.verdict}
                                    label={ruleLabels[rule.verdict]}
                                />
                                <div className="min-w-0 flex-1 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-1">
                                        <span className="font-medium">
                                            {rule.name}
                                        </span>
                                        {rule.blocking ? (
                                            <Badge variant="warning">
                                                {t(
                                                    'brand_compliance.blocking',
                                                    'Blocking'
                                                )}
                                            </Badge>
                                        ) : null}
                                        <span className="text-muted-foreground">
                                            {t(
                                                'brand_compliance.weight',
                                                'Weight {{weight}}',
                                                {weight: rule.weight}
                                            )}
                                        </span>
                                    </div>
                                    {rule.explanation ? (
                                        <p className="text-muted-foreground">
                                            {rule.explanation}
                                        </p>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : !data.isLoading ? (
                <p className="text-xs text-muted-foreground">
                    {t('brand_compliance.not_checked', 'Not checked yet')}
                </p>
            ) : null}
        </div>
    );
}

function RuleIcon({verdict, label}: {verdict: RuleVerdict; label: string}) {
    const className = 'mt-0.5 size-4 shrink-0';
    switch (verdict) {
        case 'pass':
            return (
                <CircleCheckIcon
                    className={cn(className, 'text-green-600')}
                    aria-label={label}
                    role="img"
                />
            );
        case 'fail':
            return (
                <CircleXIcon
                    className={cn(className, 'text-destructive')}
                    aria-label={label}
                    role="img"
                />
            );
        default:
            return (
                <CircleMinusIcon
                    className={cn(className, 'text-muted-foreground')}
                    aria-label={label}
                    role="img"
                />
            );
    }
}
