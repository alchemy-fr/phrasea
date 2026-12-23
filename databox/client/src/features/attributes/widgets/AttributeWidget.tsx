'use client';

import {useTranslation} from 'react-i18next';
import {
    AttributeDefinition,
    AttributeType,
    Privacy,
    AssetStatus,
} from '@/types/api';
import {Input, Textarea} from '@alchemy/ui/ui/input';
import {SimpleSelect} from '@alchemy/ui/ui/select';
import {AttributeEntitySelect, UserSelect} from '@/components/form/selects';
import {PrivacyField} from '@/components/form/PrivacyField';
import {assetStatusLabels} from '@/features/attributes/types/registry';
import {idFromIri} from '@/lib/utils/iri';
import {cn} from '@alchemy/ui/utils/cn';
import {HierarchyEntitySelect} from '@/features/attributes/hierarchy/HierarchyEntitySelect';
import {isHierarchyEntityField} from '@/features/attributes/hierarchy/hierarchyField';
import {ColorInput} from '@/components/ui/color-input';

export type AttributeWidgetProps = {
    'id': string;
    'definition': AttributeDefinition;
    'value': unknown;
    /** `item` is the selected object for relation types (entity, user) */
    'onChange': (value: unknown, item?: unknown) => void;
    'disabled'?: boolean;
    'readOnly'?: boolean;
    'autoFocus'?: boolean;
    /** bulk editor: several assets have different values */
    'indeterminate'?: boolean;
    'rtl'?: boolean;
    'onKeyDown'?: React.KeyboardEventHandler;
    'className'?: string;
    /** The help and the error of the field, for the text and number inputs */
    'aria-describedby'?: string;
    'aria-invalid'?: boolean;
};

function str(v: unknown): string {
    return v === null || v === undefined
        ? ''
        : typeof v === 'object'
          ? JSON.stringify(v, null, 2)
          : String(v);
}

/**
 * Edit widget for an attribute value, picked from the definition type.
 */
export function AttributeWidget(props: AttributeWidgetProps) {
    const {t} = useTranslation();
    const {
        id,
        definition,
        value,
        onChange,
        disabled,
        readOnly,
        autoFocus,
        indeterminate,
        rtl,
        onKeyDown,
        className,
        'aria-describedby': describedBy,
        'aria-invalid': invalid,
    } = props;
    // The name of the attribute, whatever is around the field: one of several
    // values, a language, the panel of the batch editor
    const label = definition.displayName ?? definition.name;
    const common = {
        id,
        'aria-label': label,
        'aria-describedby': describedBy,
        'aria-invalid': invalid || undefined,
        disabled,
        readOnly,
        autoFocus,
        'dir': rtl ? ('rtl' as const) : undefined,
        onKeyDown,
        'placeholder': indeterminate
            ? t('attribute.multiple_values', '[multiple values]')
            : undefined,
        'className': cn(
            indeterminate && 'italic placeholder:text-warning-foreground',
            className
        ),
    };

    switch (definition.type) {
        case AttributeType.Textarea:
            return (
                <Textarea
                    {...common}
                    value={str(value)}
                    onChange={e => onChange(e.target.value)}
                />
            );
        case AttributeType.Code:
        case AttributeType.Json:
        case AttributeType.Html:
        case AttributeType.WebVtt:
            return (
                <Textarea
                    {...common}
                    value={str(value)}
                    onChange={e => onChange(e.target.value)}
                    className={cn(
                        'min-h-32 font-mono text-xs',
                        common.className
                    )}
                    spellCheck={false}
                />
            );
        case AttributeType.Number:
        case AttributeType.Duration:
        case AttributeType.FileSize:
            return (
                <Input
                    {...common}
                    type="number"
                    step="any"
                    value={str(value)}
                    onChange={e =>
                        onChange(
                            e.target.value === ''
                                ? undefined
                                : Number(e.target.value)
                        )
                    }
                />
            );
        case AttributeType.Date:
            return (
                <Input
                    {...common}
                    type="date"
                    value={str(value).slice(0, 10)}
                    onChange={e => onChange(e.target.value || undefined)}
                />
            );
        case AttributeType.DateTime:
            return (
                <Input
                    {...common}
                    type="datetime-local"
                    step={1}
                    value={str(value).slice(0, 19)}
                    onChange={e => onChange(e.target.value || undefined)}
                />
            );
        case AttributeType.Boolean:
            return (
                <SimpleSelect
                    id={id}
                    aria-label={label}
                    value={
                        value === true
                            ? 'true'
                            : value === false
                              ? 'false'
                              : indeterminate
                                ? undefined
                                : 'null'
                    }
                    onValueChange={v =>
                        onChange(
                            v === 'true'
                                ? true
                                : v === 'false'
                                  ? false
                                  : undefined
                        )
                    }
                    disabled={disabled || readOnly}
                    placeholder={
                        indeterminate
                            ? t(
                                  'attribute.multiple_values',
                                  '[multiple values]'
                              )
                            : undefined
                    }
                    options={[
                        {
                            value: 'null',
                            label: t('attribute.boolean.not_set', 'Not set'),
                        },
                        {value: 'true', label: t('common.yes', 'Yes')},
                        {value: 'false', label: t('common.no', 'No')},
                    ]}
                />
            );
        case AttributeType.Color:
            return (
                <ColorInput
                    id={id}
                    aria-label={label}
                    value={str(value)}
                    onChange={v => onChange(v || undefined)}
                    disabled={disabled}
                    readOnly={readOnly}
                />
            );
        case AttributeType.GeoPoint: {
            const text =
                value && typeof value === 'object'
                    ? `${(value as any).lat}, ${(value as any).lng}`
                    : str(value);

            return (
                <Input
                    {...common}
                    value={text}
                    placeholder={common.placeholder ?? 'lat, lng'}
                    onChange={e => onChange(e.target.value || undefined)}
                />
            );
        }
        case AttributeType.Entity: {
            const listId = definition.entityList
                ? typeof definition.entityList === 'string'
                    ? idFromIri(definition.entityList)
                    : definition.entityList.id
                : undefined;
            // "Accept new values from attribute fields": a typed value is added
            // to the list (under the level being browsed in a hierarchy)
            const allowNew =
                typeof definition.entityList === 'object'
                    ? !!definition.entityList?.allowNewValues
                    : true;
            const entityValue = value
                ? typeof value === 'object'
                    ? (value as any).id
                    : String(value)
                : undefined;
            if (isHierarchyEntityField(definition)) {
                return (
                    <HierarchyEntitySelect
                        id={id}
                        aria-label={label}
                        listId={listId}
                        definitionId={definition.id}
                        depthMin={definition.entityHierarchyDepthMin}
                        depthMax={definition.entityHierarchyDepthMax}
                        allowNewValues={allowNew}
                        disabled={disabled || readOnly}
                        value={entityValue}
                        onChange={(v, entity) => onChange(v, entity)}
                    />
                );
            }

            return (
                <AttributeEntitySelect
                    id={id}
                    aria-label={label}
                    listId={listId}
                    definitionId={definition.id}
                    allowNewValues={allowNew}
                    disabled={disabled || readOnly}
                    value={entityValue}
                    onChange={(v, entity) => onChange(v, entity)}
                />
            );
        }
        case AttributeType.User:
            return (
                <UserSelect
                    id={id}
                    aria-label={label}
                    disabled={disabled || readOnly}
                    value={
                        value
                            ? typeof value === 'object'
                                ? (value as any).id
                                : String(value)
                            : undefined
                    }
                    onChange={(v, users) => onChange(v, users?.[0])}
                />
            );
        case AttributeType.Privacy:
            return (
                <PrivacyField
                    value={
                        typeof value === 'number'
                            ? (value as Privacy)
                            : undefined
                    }
                    onChange={v => onChange(v)}
                    disabled={disabled || readOnly}
                    allowUnset
                    label={definition.displayName}
                />
            );
        case AttributeType.AssetStatus:
            return (
                <SimpleSelect
                    id={id}
                    aria-label={label}
                    value={
                        value === undefined || value === null
                            ? undefined
                            : String(value)
                    }
                    onValueChange={v => onChange(Number(v))}
                    disabled={disabled || readOnly}
                    options={Object.entries(assetStatusLabels(t)).map(
                        ([k, label]) => ({value: k, label})
                    )}
                />
            );
        case AttributeType.Text:
        default:
            return (
                <Input
                    {...common}
                    type="text"
                    value={str(value)}
                    onChange={e => onChange(e.target.value)}
                />
            );
    }
}

export {AssetStatus};
