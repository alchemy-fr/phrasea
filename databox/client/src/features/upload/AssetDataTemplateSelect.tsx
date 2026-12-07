'use client';

import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import {LayoutTemplateIcon} from 'lucide-react';
import type {AssetDataTemplate} from '@/types/api';
import {FormRow} from '@alchemy/ui/ui/input';
import {Chip} from '@alchemy/ui/ui/misc';
import {AssetDataTemplateCombobox} from './AssetDataTemplateCombobox';

/**
 * Applies value templates (privacy, attributes) to the upload form.
 */
export function AssetDataTemplateSelect({
    workspaceId,
    collectionId,
    value,
    onChange,
    onApply,
}: {
    workspaceId: string;
    collectionId?: string;
    value: string[];
    onChange: (ids: string[]) => void;
    onApply: (template: AssetDataTemplate) => void;
}) {
    const {t} = useTranslation();
    // Names of the applied templates, for their chips
    const [names, setNames] = useState<Record<string, string>>({});

    return (
        <FormRow label={t('upload.templates', 'Value templates')}>
            <div className="space-y-2">
                <AssetDataTemplateCombobox
                    workspaceId={workspaceId}
                    collectionId={collectionId}
                    onSelect={(id, label) => {
                        if (value.includes(id)) {
                            return false;
                        }
                        if (label) {
                            setNames(n => ({...n, [id]: label}));
                        }
                        onChange([...value, id]);
                    }}
                    onError={id => onChange(value.filter(v => v !== id))}
                    onApply={onApply}
                />
                {value.length > 0 ? (
                    <div className="flex flex-wrap gap-1">
                        {value.map(id => (
                            <Chip
                                key={id}
                                size="sm"
                                icon={<LayoutTemplateIcon className="size-3" />}
                                onRemove={() =>
                                    onChange(value.filter(v => v !== id))
                                }
                            >
                                {names[id] ?? id}
                            </Chip>
                        ))}
                    </div>
                ) : null}
            </div>
        </FormRow>
    );
}
