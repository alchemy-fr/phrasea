'use client';

import {Fragment, ReactNode, useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import {
    BanIcon,
    MoreVerticalIcon,
    PencilIcon,
    PowerIcon,
    Trash2Icon,
} from 'lucide-react';
import {type AQLQuery, type Asset, EntityName} from '@/types/api';
import {useSearch} from '../SearchProvider';
import {BuiltInAttribute} from '../searchState';
import {parseAQL} from '../aql/parser';
import {valueToString} from '../aql/serializer';
import {getLogicalLabel, getOperatorLabel} from '../aql/operatorLabel';
import {rawTypeMap} from '../aql/validation';
import {
    AQLCondition,
    AQLExpression,
    AQLLogical,
    AQLOperator,
    AQLValueExpr,
    isEntity,
    isField,
    isLiteral,
    isLogical,
} from '../aql/types';
import {useDefinitionBySlug} from '@/features/attributes/definitionsStore';
import {useEntitiesStore, useEntity, ResolveStatus} from '../entitiesStore';
import {getAttributeType} from '@/features/attributes/types/registry';
import {useFormatContext} from '@/features/attributes/AttributeValue';
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuTrigger,
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@alchemy/ui/ui/menu';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import {ConditionDialog} from './ConditionDialog';
import {cn} from '@alchemy/ui/utils/cn';
import {iri} from '@/lib/utils/iri';
import {Tooltip} from '@alchemy/ui/ui/overlays';
import {
    conditionBounds,
    conditionCircle,
    formatDistance,
    formatLatLng,
} from '@/features/map/geo';

export function SearchConditionChip({condition}: {condition: AQLQuery}) {
    const {t} = useTranslation();
    const search = useSearch();
    const {openModal} = useModals();
    const ast = useMemo(() => parseAQL(condition.query), [condition.query]);

    const toggle = () =>
        search.upsertCondition({
            ...condition,
            disabled: condition.disabled ? undefined : true,
        });
    const invert = () =>
        search.upsertCondition({
            ...condition,
            inversed: condition.inversed ? undefined : true,
        });
    const edit = () => openModal(ConditionDialog, {condition, search});
    const remove = () => search.removeCondition(condition.id);

    const menuItems = (Item: typeof DropdownMenuItem) => (
        <>
            <Item onSelect={toggle}>
                <PowerIcon />{' '}
                {condition.disabled
                    ? t('search.condition.enable', 'Enable')
                    : t('search.condition.disable', 'Disable')}
            </Item>
            <Item onSelect={invert}>
                <BanIcon />{' '}
                {condition.inversed
                    ? t('search.condition.uninvert', 'Cancel the inversion')
                    : t('search.condition.invert', 'Invert (NOT)')}
            </Item>
            <Item onSelect={edit}>
                <PencilIcon /> {t('common.edit', 'Edit')}
            </Item>
            <Item onSelect={remove} variant="destructive">
                <Trash2Icon /> {t('common.remove', 'Remove')}
            </Item>
        </>
    );

    return (
        <ContextMenu>
            <ContextMenuTrigger asChild>
                <div
                    data-testid="search-condition"
                    data-condition-id={condition.id}
                    data-disabled={condition.disabled ? 'true' : undefined}
                    data-inversed={condition.inversed ? 'true' : undefined}
                    className={cn(
                        'group/chip inline-flex h-7 max-w-full items-center gap-1 rounded-full border pr-1 pl-2.5 text-xs transition-colors',
                        condition.disabled
                            ? 'border-warning/60 bg-warning/10 text-muted-foreground line-through decoration-warning'
                            : condition.inversed
                              ? 'border-destructive/40 bg-destructive/10 text-foreground hover:bg-destructive/15'
                              : 'border-primary/30 bg-primary/10 text-foreground hover:bg-primary/15'
                    )}
                >
                    <Tooltip content={condition.query} delayDuration={600}>
                        <button
                            type="button"
                            className="min-w-0 truncate"
                            onClick={edit}
                        >
                            <InversedExpression inversed={condition.inversed}>
                                {ast ? (
                                    <HumanizedExpression
                                        expression={ast.expression}
                                    />
                                ) : (
                                    condition.query
                                )}
                            </InversedExpression>
                        </button>
                    </Tooltip>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                className="rounded-full p-0.5 text-muted-foreground opacity-60 hover:bg-foreground/10 hover:opacity-100"
                                aria-label={t('common.more', 'More')}
                            >
                                <MoreVerticalIcon className="size-3.5" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            {menuItems(DropdownMenuItem)}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </ContextMenuTrigger>
            <ContextMenuContent>
                {menuItems(ContextMenuItem as any)}
            </ContextMenuContent>
        </ContextMenu>
    );
}

/**
 * Renders an AQL expression with display names, formatted values and
 * resolved entities (`@collection = "id"` → collection name).
 */
export function HumanizedExpression({
    expression,
}: {
    expression: AQLExpression;
}): ReactNode {
    const {t} = useTranslation();

    if (isLogical(expression)) {
        if (expression.operator === AQLLogical.NOT) {
            return (
                <>
                    <Keyword>{getLogicalLabel(t, AQLLogical.NOT)}</Keyword>{' '}
                    <HumanizedExpression
                        expression={expression.conditions[0]}
                    />
                </>
            );
        }

        return (
            <>
                {expression.conditions.map((c, i) => (
                    <Fragment key={i}>
                        {i > 0 ? (
                            <>
                                {' '}
                                <Keyword>
                                    {getLogicalLabel(t, expression.operator)}
                                </Keyword>{' '}
                            </>
                        ) : null}
                        {isLogical(c) ? (
                            <>
                                (<HumanizedExpression expression={c} />)
                            </>
                        ) : (
                            <HumanizedExpression expression={c} />
                        )}
                    </Fragment>
                ))}
            </>
        );
    }

    return <HumanizedCondition condition={expression} />;
}

/** `NOT (…)` around the expression of an inverted condition */
export function InversedExpression({
    inversed,
    children,
}: {
    inversed?: boolean;
    children: ReactNode;
}) {
    const {t} = useTranslation();

    if (!inversed) {
        return <>{children}</>;
    }

    return (
        <>
            <Keyword>{getLogicalLabel(t, AQLLogical.NOT)}</Keyword> ({children})
        </>
    );
}

function Keyword({children}: {children: ReactNode}) {
    return (
        <span className="font-semibold text-muted-foreground">{children}</span>
    );
}

function HumanizedCondition({condition}: {condition: AQLCondition}) {
    const {t, i18n} = useTranslation();
    const field = isField(condition.leftOperand)
        ? condition.leftOperand.field
        : undefined;
    const definition = useDefinitionBySlug(field);
    const label =
        definition?.displayName ??
        definition?.name ??
        field ??
        valueToString(condition.leftOperand);
    const right = condition.rightOperand;
    const values =
        right === undefined ? [] : Array.isArray(right) ? right : [right];
    const isBetween = condition.operator.includes('BETWEEN');
    const geoArea = humanizeGeoArea(condition, t, i18n.language);

    // "Similar to <asset>": the operator adds nothing to the label
    if (
        field === BuiltInAttribute.Similar &&
        condition.operator === AQLOperator.EQ
    ) {
        return (
            <>
                <span className="font-medium">{label}</span>{' '}
                <SimilarAssetThumb value={values[0]} />
                <HumanizedValues
                    values={values}
                    isBetween={false}
                    definition={definition}
                    t={t}
                />
            </>
        );
    }

    // "Image content: <phrase>": a phrase has no other operator
    if (
        field === BuiltInAttribute.Visual &&
        condition.operator === AQLOperator.EQ
    ) {
        return (
            <>
                <span className="font-medium">
                    {t('search.condition.visual', '{{label}}:', {label})}
                </span>{' '}
                <HumanizedValues
                    values={values}
                    isBetween={false}
                    definition={definition}
                    t={t}
                />
            </>
        );
    }

    return (
        <>
            <span className="font-medium">{label}</span>{' '}
            <Keyword>
                {getOperatorLabel(
                    t,
                    condition.operator,
                    definition?.type ? rawTypeMap[definition.type] : undefined
                )}
            </Keyword>{' '}
            {geoArea ?? (
                <HumanizedValues
                    values={values}
                    isBetween={isBetween}
                    definition={
                        condition.operator.startsWith('WITHIN_')
                            ? undefined
                            : definition
                    }
                    t={t}
                />
            )}
        </>
    );
}

/** Thumbnail of the reference asset of a `@similar` condition */
function SimilarAssetThumb({value}: {value: AQLValueExpr | undefined}) {
    const literal =
        value !== undefined && isLiteral(value) ? value.literal : undefined;
    const entry = useEntity(
        literal ? iri(EntityName.Asset, literal) : undefined
    );
    const file =
        entry && typeof entry === 'object'
            ? (entry as Partial<Asset>).thumbnail?.file
            : undefined;
    if (!file?.url || !file.type?.startsWith('image/')) {
        return null;
    }

    return (
        // eslint-disable-next-line @next/next/no-img-element
        <img
            src={file.url}
            alt=""
            data-testid="similar-asset-thumb"
            className="mr-1 inline-block size-5 rounded-sm object-cover align-middle"
            draggable={false}
        />
    );
}

/**
 * The arguments of the geo operators are coordinates and a distance, not
 * values of the geo point field: its formatter cannot render them.
 */
function humanizeGeoArea(
    condition: AQLCondition,
    t: ReturnType<typeof useTranslation>['t'],
    lang: string
): string | undefined {
    const circle = conditionCircle(condition);
    if (circle) {
        return t('search.condition.geo.circle', {
            defaultValue: '{{radius}} around {{center}}',
            radius: formatDistance(circle.radius, lang),
            center: formatLatLng(circle),
        });
    }
    const bounds = conditionBounds(condition);
    if (bounds) {
        return t('search.condition.geo.rectangle', {
            defaultValue: 'from {{topLeft}} to {{bottomRight}}',
            topLeft: formatLatLng({lat: bounds.top, lng: bounds.left}),
            bottomRight: formatLatLng({
                lat: bounds.bottom,
                lng: bounds.right,
            }),
        });
    }

    return undefined;
}

function HumanizedValues({
    values,
    isBetween,
    definition,
    t,
}: {
    values: AQLValueExpr[];
    isBetween: boolean;
    definition: ReturnType<typeof useDefinitionBySlug>;
    t: ReturnType<typeof useTranslation>['t'];
}) {
    return (
        <>
            {values.length > 1 && !isBetween ? '(' : ''}
            {values.map((v, i) => (
                <Fragment key={i}>
                    {i === 0 ? null : isBetween ? (
                        <Keyword>
                            {' '}
                            {getLogicalLabel(t, AQLLogical.AND)}{' '}
                        </Keyword>
                    ) : (
                        ', '
                    )}
                    <HumanizedValue value={v} definition={definition} t={t} />
                </Fragment>
            ))}
            {values.length > 1 && !isBetween ? ')' : ''}
        </>
    );
}

function HumanizedValue({
    value,
    definition,
    t,
}: {
    value: AQLValueExpr;
    definition: ReturnType<typeof useDefinitionBySlug>;
    t: ReturnType<typeof useTranslation>['t'];
}) {
    const ctx = useFormatContext();
    const request = useEntitiesStore(s => s.request);
    const typeDef = definition ? getAttributeType(definition.type) : undefined;
    const entityName = typeDef?.entity;
    const literal = isLiteral(value) ? value.literal : undefined;
    const entityIri =
        entityName && literal ? iri(entityName, literal) : undefined;
    const resolved = useEntitiesStore(s =>
        entityIri ? s.index[entityIri] : undefined
    );
    if (entityIri && resolved === undefined) {
        request(entityIri);
    }

    if (value === true) return <>{t('aql.constant.yes', 'Yes')}</>;
    if (value === false) return <>{t('aql.constant.no', 'No')}</>;
    if (value === null) return <>{t('aql.constant.null', 'Null')}</>;
    if (isEntity(value)) {
        return <EntityPill label={value.label} />;
    }
    if (entityIri) {
        if (resolved === undefined) {
            return <span className="text-muted-foreground">…</span>;
        }
        if (resolved === ResolveStatus.NotFound) {
            return (
                <EntityPill label={t('entity.not_found', 'Not found')} muted />
            );
        }
        if (resolved === ResolveStatus.NotAllowed) {
            return (
                <EntityPill
                    label={t('entity.not_allowed', 'Not allowed')}
                    muted
                />
            );
        }

        return (
            <EntityPill
                label={
                    typeDef!.formatString(resolved, undefined, ctx) || literal!
                }
            />
        );
    }
    if (isLiteral(value) && typeDef) {
        return (
            <>
                {typeDef.formatString(value.literal, undefined, ctx) ||
                    `"${value.literal}"`}
            </>
        );
    }
    if (typeof value === 'number' && typeDef) {
        return (
            <>{typeDef.formatString(value, undefined, ctx) || String(value)}</>
        );
    }

    return <>{valueToString(value)}</>;
}

function EntityPill({label, muted}: {label: string; muted?: boolean}) {
    return (
        <span
            className={cn(
                'inline-flex max-w-48 items-center truncate rounded-sm bg-background/70 px-1 align-baseline font-medium',
                muted && 'text-muted-foreground italic'
            )}
        >
            {label}
        </span>
    );
}
