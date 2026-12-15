'use client';

import {useState, useMemo} from 'react';
import {useTranslation} from 'react-i18next';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {
    FilterIcon,
    InfoIcon,
    LayoutGridIcon,
    ListOrderedIcon,
    SaveIcon,
    ShieldIcon,
} from 'lucide-react';
import {toast} from 'sonner';
import type {DisplayProfile} from '@/types/api';
import {getProfile, putProfile} from '@/lib/api/misc';
import {
    DialogTab,
    TabbedRouteDialogShell,
} from '@/components/modals/TabbedRouteDialog';
import {LoadPlaceholder} from '@/components/modals/LoadPlaceholder';
import {routes} from '@/lib/routes';
import {InfoRow} from '@/features/assets/view/AssetInfoList';
import {UserChip} from '@/components/chips';
import {Badge} from '@alchemy/ui/ui/misc';
import {formatDateTime} from '@/lib/utils/format';
import {Button} from '@alchemy/ui/ui/button';
import {FormRow, Input, Textarea} from '@alchemy/ui/ui/input';
import {LabeledControl, Switch} from '@alchemy/ui/ui/controls';
import {AclEditor} from '@/features/permissions/AclEditor';
import {genericPermissions} from '@/features/permissions/permissionDefinitions';
import {PermissionObject} from '@/features/permissions/permissionTypes';
import {useProfileStore} from '../profileStore';
import {profileName} from '../profileName';
import {ProfileAttributesTab} from './ProfileAttributesTab';
import {ProfileGridTab} from './ProfileGridTab';
import {ProfileFiltersTab} from './ProfileFiltersTab';
import {useInstanceCapabilities} from '@/features/permissions/useInstanceCapabilities';
import {profileQueryKey} from './useProfileEditing';
import {useDirtyState} from '@alchemy/ui/navigation/unsavedChanges';

export type ProfileTabProps = {profile: DisplayProfile; refresh: () => void};

/** Shared by the shell and the tab content: one query, one request. */
function useProfile(profileId: string) {
    const upsert = useProfileStore(s => s.upsert);

    return useQuery({
        queryKey: profileQueryKey(profileId),
        queryFn: async () => {
            const p = await getProfile(profileId);
            upsert(p);

            return p;
        },
    });
}

function useTabs(profile?: DisplayProfile): DialogTab<ProfileTabProps>[] {
    const {t} = useTranslation();
    const canEdit = !!profile?.capabilities.edit;

    return [
        {
            id: 'general',
            title: t('profile.manage.general', 'General'),
            icon: <InfoIcon />,
            component: GeneralTab,
        },
        {
            id: 'attributes',
            title: t('profile.manage.attributes', 'Asset attributes'),
            icon: <ListOrderedIcon />,
            component: ProfileAttributesTab,
            enabled: canEdit,
        },
        {
            id: 'grid',
            title: t('profile.grid_card', 'Grid card'),
            icon: <LayoutGridIcon />,
            component: ProfileGridTab,
            enabled: canEdit,
        },
        {
            id: 'filters',
            title: t('profile.manage.filters', 'Search filters'),
            icon: <FilterIcon />,
            component: ProfileFiltersTab,
            enabled: canEdit,
        },
        {
            id: 'permissions',
            title: t('collection.manage.permissions', 'Permissions'),
            icon: <ShieldIcon />,
            component: PermissionsTab,
            enabled: canEdit || !!profile?.capabilities.editPermissions,
        },
    ];
}

export function ProfileManageShell({profileId}: {profileId: string}) {
    const {t} = useTranslation();
    const query = useProfile(profileId);
    const profile = query.data;
    const tabs = useTabs(profile);

    // Stable: every tab kept mounted receives it, and is memoized (`refetch`
    // is stable, the query result object is not)
    const {refetch} = query;
    const baseProps = useMemo(
        () => (profile ? {profile, refresh: () => void refetch()} : undefined),
        [profile, refetch]
    );

    return (
        <TabbedRouteDialogShell
            title={t('profile.manage.title', 'Display profile')}
            subtitle={profile ? profileName(profile, t) : undefined}
            tabs={tabs}
            baseProps={baseProps}
            buildTabHref={tab => routes.profileManage(profileId, tab)}
            size="xl"
            placeholder={
                profile ? undefined : <LoadPlaceholder error={query.error} />
            }
        />
    );
}

/** The profile settings (read-only without the edit right) and its facts */
function GeneralTab(props: ProfileTabProps) {
    const {profile} = props;
    const {t, i18n} = useTranslation();

    return (
        <div className="grid max-w-4xl gap-8 md:grid-cols-[3fr_2fr]">
            {profile.capabilities.edit ? (
                <SettingsForm {...props} />
            ) : (
                <dl className="divide-y">
                    <InfoRow label={t('common.name', 'Name')}>
                        {profileName(profile, t)}
                    </InfoRow>
                    {profile.description ? (
                        <InfoRow label={t('common.description', 'Description')}>
                            {profile.description}
                        </InfoRow>
                    ) : null}
                </dl>
            )}
            <dl className="divide-y self-start rounded-lg border bg-muted/30 px-3 text-sm">
                {profile.owner ? (
                    <InfoRow label={t('asset.info.owner', 'Owner')}>
                        <UserChip user={profile.owner} size="sm" />
                    </InfoRow>
                ) : null}
                <InfoRow label={t('common.visibility', 'Visibility')}>
                    <Badge variant={profile.public ? 'success' : 'muted'}>
                        {profile.public
                            ? t('common.public', 'Public')
                            : t('common.private', 'Private')}
                    </Badge>
                </InfoRow>
                {profile.defaultProfile ? (
                    <InfoRow
                        label={t('profile.default_profile', 'Default profile')}
                    >
                        <Badge variant="success">
                            {t('common.yes', 'Yes')}
                        </Badge>
                    </InfoRow>
                ) : null}
                <InfoRow label={t('asset.info.created_at', 'Created at')}>
                    {formatDateTime(profile.createdAt, 'medium', i18n.language)}
                </InfoRow>
                <InfoRow label={t('asset.info.updated_at', 'Updated at')}>
                    {formatDateTime(profile.updatedAt, 'medium', i18n.language)}
                </InfoRow>
            </dl>
        </div>
    );
}

function SettingsForm({profile, refresh}: ProfileTabProps) {
    const {t} = useTranslation();
    const upsert = useProfileStore(s => s.upsert);
    const [name, setName] = useState(profile.name);
    const [description, setDescription] = useState(profile.description ?? '');
    const [saving, setSaving] = useState(false);
    const {markSaved} = useDirtyState({name, description});

    const save = async () => {
        setSaving(true);
        try {
            const saved = await putProfile(profile.id, {
                name,
                description,
            });
            upsert(saved);
            markSaved();
            refresh();
            toast.success(t('profile.saved', 'Profile saved'));
        } catch (e: any) {
            toast.error(e?.message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <form
            className="space-y-3"
            onSubmit={e => {
                e.preventDefault();
                void save();
            }}
        >
            <FormRow label={t('common.name', 'Name')} htmlFor="profile-name">
                <Input
                    id="profile-name"
                    value={name}
                    onChange={e => setName(e.target.value)}
                />
            </FormRow>
            <FormRow
                label={t('common.description', 'Description')}
                htmlFor="profile-description"
            >
                <Textarea
                    id="profile-description"
                    value={description}
                    onChange={e => setDescription(e.target.value)}
                />
            </FormRow>
            <div className="flex justify-end">
                <Button type="submit" loading={saving} disabled={!name.trim()}>
                    <SaveIcon /> {t('common.save', 'Save')}
                </Button>
            </div>
        </form>
    );
}

/**
 * Who sees the profile: public or not (saved at once), then the ACL. Making
 * the profile private only takes the edit right; making it public also takes
 * the share right, and the ACL the permissions one. Its readers are also the
 * ones it applies to when it is a default profile, which takes the instance
 * capability.
 */
function PermissionsTab({profile}: ProfileTabProps) {
    const {t} = useTranslation();
    const queryClient = useQueryClient();
    const upsert = useProfileStore(s => s.upsert);
    const reloadUserDefault = useProfileStore(s => s.reloadUserDefault);
    const {assignDefaultProfile} = useInstanceCapabilities();
    const [isPublic, setIsPublic] = useState(!!profile.public);
    const [isDefault, setIsDefault] = useState(!!profile.defaultProfile);
    const [saving, setSaving] = useState(false);
    const publishDenied = !profile.capabilities.share && !isPublic;

    const save = async (
        data: Pick<DisplayProfile, 'public' | 'defaultProfile'>
    ) => {
        setSaving(true);
        try {
            const saved = await putProfile(profile.id, data);
            upsert(saved);
            // The items may have edits in flight: only the flags change
            queryClient.setQueryData<DisplayProfile>(
                profileQueryKey(profile.id),
                p =>
                    p && {
                        ...p,
                        public: saved.public,
                        defaultProfile: saved.defaultProfile,
                        updatedAt: saved.updatedAt,
                    }
            );
            // Who reads it, or whether it is a default, decides the default
            void reloadUserDefault();

            return true;
        } catch (e: any) {
            toast.error(e?.message);

            return false;
        } finally {
            setSaving(false);
        }
    };

    const changePublic = async (value: boolean) => {
        setIsPublic(value);
        if (!(await save({public: value}))) {
            setIsPublic(!value);
            return;
        }
        toast.success(
            value
                ? t('profile.now_public', 'The profile is now public')
                : t('profile.now_private', 'The profile is now private')
        );
    };

    const changeDefault = async (value: boolean) => {
        setIsDefault(value);
        if (!(await save({defaultProfile: value}))) {
            setIsDefault(!value);
            return;
        }
        toast.success(
            value
                ? t('profile.now_default', 'The profile is now a default one')
                : t(
                      'profile.no_longer_default',
                      'The profile is no longer a default one'
                  )
        );
    };

    return (
        <div className="space-y-6">
            {profile.capabilities.edit ? (
                <section className="max-w-2xl space-y-3 rounded-lg border p-3">
                    <LabeledControl
                        label={t('common.public', 'Public')}
                        description={
                            publishDenied
                                ? t(
                                      'profile.public_not_allowed',
                                      'You are not allowed to share profiles.'
                                  )
                                : t(
                                      'profile.public_help',
                                      'Every user can select a public profile.'
                                  )
                        }
                    >
                        <Switch
                            data-testid="profile-public"
                            checked={isPublic}
                            disabled={saving || publishDenied}
                            onCheckedChange={v => void changePublic(v)}
                        />
                    </LabeledControl>
                    {assignDefaultProfile ? (
                        <LabeledControl
                            label={t(
                                'profile.default_profile',
                                'Default profile'
                            )}
                            description={t(
                                'profile.default_profile_help',
                                'Applied to the users who read this profile while they have not chosen one. A profile shared with them wins over a public one, then the oldest.'
                            )}
                        >
                            <Switch
                                data-testid="profile-default-profile"
                                checked={isDefault}
                                disabled={saving}
                                onCheckedChange={v => void changeDefault(v)}
                            />
                        </LabeledControl>
                    ) : null}
                </section>
            ) : null}
            {profile.capabilities.editPermissions ? (
                <AclEditor
                    objectType={PermissionObject.Profile}
                    objectId={profile.id}
                    definitions={genericPermissions(t)}
                />
            ) : null}
        </div>
    );
}
