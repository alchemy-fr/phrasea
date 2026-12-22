import {useState} from 'react';
import {useTranslation} from 'react-i18next';
import type {TFunction} from 'i18next';
import {useQuery} from '@tanstack/react-query';
import {CheckIcon, XIcon} from 'lucide-react';
import {
    type Asset,
    type AssetAccess,
    type AssetAccessGrant,
    type AssetAccessSource,
    type AssetPermission,
    AssetStatus,
    type AssetUserAccess,
    Privacy,
} from '@/types/api';
import {UserSelect} from '@/components/form/selects';
import {getAssetUserAccess} from '@/lib/api/assetAudit';
import {getUserDisplayName} from '@/lib/users';
import {Alert, Badge} from '@alchemy/ui/ui/misc';
import {Label} from '@alchemy/ui/ui/input';
import {AuditNote, AuditSection, AuditTabState} from './AuditTabState';
import {useAssetAudit} from './useAssetAudit';

function permissionLabels(t: TFunction): Record<AssetPermission, string> {
    return {
        view: t('asset_audit.permission.view', 'View'),
        edit_attributes: t(
            'asset_audit.permission.edit_attributes',
            'Edit attributes'
        ),
        edit: t('asset_audit.permission.edit', 'Manage'),
        share: t('asset_audit.permission.share', 'Share'),
        delete: t('asset_audit.permission.delete', 'Delete'),
        owner: t('asset_audit.permission.owner', 'Owner'),
        edit_permissions: t(
            'asset_audit.permission.edit_permissions',
            'Edit permissions'
        ),
    };
}

/** Who may see the asset and why, and what a given user may do on it */
export function AccessTab({asset}: {asset: Asset}) {
    const {t} = useTranslation();
    const audit = useAssetAudit(asset.id);

    return (
        <div className="space-y-6 pb-2" data-testid="asset-audit-access">
            <AuditTabState query={audit}>
                {({access}) => (
                    <>
                        <Audience access={access} />
                        <AuditSection
                            title={t(
                                'asset_audit.grants.title',
                                'People and groups with access'
                            )}
                        >
                            <Grants grants={access.grants} />
                            <AuditNote>
                                {t(
                                    'asset_audit.grants.note',
                                    'The administrators access every asset and are not listed.'
                                )}
                            </AuditNote>
                        </AuditSection>
                    </>
                )}
            </AuditTabState>
            <UserAccessTest assetId={asset.id} />
        </div>
    );
}

function audienceLabel(privacy: Privacy, t: TFunction): string {
    switch (privacy) {
        case Privacy.Secret:
            return t(
                'asset_audit.audience.secret',
                'Only the people and groups below can see this asset.'
            );
        case Privacy.PrivateInWorkspace:
            return t(
                'asset_audit.audience.private_in_workspace',
                'The users of the workspace may know that this asset exists, but only the people and groups below can see it.'
            );
        case Privacy.PublicInWorkspace:
            return t(
                'asset_audit.audience.public_in_workspace',
                'Every signed-in user of the workspace can see this asset.'
            );
        case Privacy.Private:
            return t(
                'asset_audit.audience.private',
                'Every user of the workspace can see this asset; the others may only know that it exists.'
            );
        case Privacy.PublicForUsers:
            return t(
                'asset_audit.audience.public_for_users',
                'Every signed-in user can see this asset.'
            );
        case Privacy.Public:
            return t(
                'asset_audit.audience.public',
                'Everyone can see this asset, even without signing in.'
            );
    }
}

function sourceLabel(source: AssetAccessSource, t: TFunction): string {
    if (source.type === 'asset') {
        return t('asset_audit.source.asset', 'This asset');
    }
    if (source.hidden) {
        return {
            collection: t(
                'asset_audit.source.hidden_collection',
                'A collection you cannot see'
            ),
            story: t(
                'asset_audit.source.hidden_story',
                'A story you cannot see'
            ),
            workspace: t('asset_audit.source.workspace', 'Workspace'),
        }[source.type];
    }

    const name = source.name || source.id;

    return {
        collection: t(
            'asset_audit.source.collection_named',
            'Collection “{{name}}”',
            {name}
        ),
        story: t('asset_audit.source.story_named', 'Story “{{name}}”', {name}),
        workspace: t(
            'asset_audit.source.workspace_named',
            'Workspace “{{name}}”',
            {name}
        ),
    }[source.type];
}

function Audience({access}: {access: AssetAccess}) {
    const {t} = useTranslation();
    const {conditions, privacySource} = access;
    const notes = [
        !conditions.workspacePublic
            ? t(
                  'asset_audit.condition.workspace',
                  'Everyone also needs access to the workspace.'
              )
            : undefined,
        conditions.termsRequired
            ? t(
                  'asset_audit.condition.terms',
                  'The terms of the workspace must be accepted.'
              )
            : undefined,
        conditions.attributeFilterRules
            ? t(
                  'asset_audit.condition.attribute_filter',
                  'The attribute filter rules of the workspace may hide the asset from some users.'
              )
            : undefined,
        conditions.deleted
            ? t(
                  'asset_audit.condition.deleted',
                  'The asset is in the trash: only the users allowed to delete it can see it.'
              )
            : undefined,
        conditions.status !== undefined &&
        conditions.status !== AssetStatus.Accepted
            ? t(
                  'asset_audit.condition.quarantine',
                  'The asset is not accepted yet: only the users managing the quarantine can see it.'
              )
            : undefined,
    ].filter(Boolean);

    return (
        <div
            data-testid="asset-audit-audience"
            className="space-y-2 rounded-md border bg-card p-3 text-sm"
        >
            <p className="font-medium">{audienceLabel(access.privacy, t)}</p>
            {privacySource.type !== 'asset' ? (
                <p className="text-muted-foreground">
                    {t(
                        'asset_audit.audience.source',
                        'This visibility comes from: {{source}}',
                        {source: sourceLabel(privacySource, t)}
                    )}
                </p>
            ) : null}
            {notes.length ? (
                <ul className="list-disc space-y-0.5 pl-5 text-muted-foreground">
                    {notes.map(note => (
                        <li key={note}>{note}</li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

function principalLabel(grant: AssetAccessGrant, t: TFunction): string {
    switch (grant.principal) {
        case 'all_users':
            return t('acl.all_users', 'All users');
        case 'all_groups':
            return t('acl.all_groups', 'All groups');
        case 'group':
            return grant.group?.name ?? grant.group?.id ?? '';
        case 'user':
            return grant.user ? getUserDisplayName(grant.user) : '';
    }
}

function Grants({grants}: {grants: AssetAccessGrant[]}) {
    const {t} = useTranslation();
    const labels = permissionLabels(t);

    if (!grants.length) {
        return (
            <p className="text-sm text-muted-foreground">
                {t(
                    'asset_audit.grants.empty',
                    'No one has a right of their own.'
                )}
            </p>
        );
    }

    return (
        // Each row is stacked on a narrow screen, where the header is only read out
        <table className="block w-full rounded-md border text-sm sm:table">
            <thead className="sr-only text-left text-xs text-muted-foreground sm:not-sr-only sm:table-header-group">
                <tr>
                    <th scope="col" className="px-3 py-2 font-medium">
                        {t('asset_audit.grants.principal', 'Who')}
                    </th>
                    <th scope="col" className="px-3 py-2 font-medium">
                        {t('asset_audit.grants.permissions', 'Rights')}
                    </th>
                    <th scope="col" className="px-3 py-2 font-medium">
                        {t('asset_audit.grants.source', 'Comes from')}
                    </th>
                </tr>
            </thead>
            <tbody className="block sm:table-row-group">
                {grants.map((grant, i) => (
                    <tr
                        key={i}
                        data-testid="asset-audit-grant"
                        className="block border-t px-3 py-2 align-top first:border-t-0 sm:table-row sm:first:border-t"
                    >
                        <td className="block py-0.5 font-medium break-words sm:table-cell sm:px-3 sm:py-2">
                            {principalLabel(grant, t)}
                            {grant.principal === 'group' ? (
                                <span className="ml-1.5 text-xs font-normal text-muted-foreground">
                                    {t('asset_audit.grants.group', 'Group')}
                                </span>
                            ) : null}
                        </td>
                        <td className="block py-0.5 sm:table-cell sm:px-3 sm:py-2">
                            <span className="flex flex-wrap gap-1">
                                {grant.permissions.map(permission => (
                                    <Badge key={permission} variant="secondary">
                                        {labels[permission]}
                                    </Badge>
                                ))}
                            </span>
                        </td>
                        <td className="block py-0.5 text-muted-foreground sm:table-cell sm:px-3 sm:py-2">
                            {sourceLabel(grant.source, t)}
                            {' · '}
                            {grant.reason === 'owner'
                                ? t('asset_audit.reason.owner', 'owner')
                                : t(
                                      'asset_audit.reason.ace',
                                      'granted permission'
                                  )}
                        </td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

function UserAccessTest({assetId}: {assetId: string}) {
    const {t} = useTranslation();
    const [userId, setUserId] = useState<string>();
    const access = useQuery({
        queryKey: ['asset-audit', assetId, 'user', userId],
        queryFn: () => getAssetUserAccess(assetId, userId!),
        enabled: !!userId,
        // The rights of the user may have changed since the last test
        gcTime: 0,
    });

    return (
        <AuditSection
            title={t('asset_audit.test.title', 'Test a user')}
            testId="asset-audit-user-test"
        >
            <div className="max-w-md space-y-1">
                <Label htmlFor="asset-audit-user">
                    {t('asset_audit.test.user', 'User')}
                </Label>
                <UserSelect
                    id="asset-audit-user"
                    value={userId}
                    onChange={(id?: string) => setUserId(id || undefined)}
                />
            </div>
            <div aria-live="polite">
                {userId ? (
                    <AuditTabState query={access}>
                        {data => <UserAccessResult access={data} />}
                    </AuditTabState>
                ) : null}
            </div>
        </AuditSection>
    );
}

function denialLabel(
    denial: AssetUserAccess['denials'][number],
    t: TFunction
): string {
    return {
        workspace: t(
            'asset_audit.denial.workspace',
            'They have no access to the workspace.'
        ),
        terms: t(
            'asset_audit.denial.terms',
            'They have not accepted the terms of the workspace.'
        ),
        attribute_filter: t(
            'asset_audit.denial.attribute_filter',
            'An attribute filter rule hides the asset from them.'
        ),
        deleted: t(
            'asset_audit.denial.deleted',
            'The asset is in the trash and they may not delete it.'
        ),
        quarantine: t(
            'asset_audit.denial.quarantine',
            'The asset is not accepted yet and they do not manage the quarantine.'
        ),
        no_grant: t(
            'asset_audit.denial.no_grant',
            'Neither its visibility nor any right opens the asset to them.'
        ),
    }[denial];
}

function UserAccessResult({access}: {access: AssetUserAccess}) {
    const {t} = useTranslation();
    const labels = permissionLabels(t);
    const {permissions} = access;

    if (!access.available || !permissions) {
        return (
            <Alert variant="warning" data-testid="asset-audit-user-result">
                {t(
                    'asset_audit.test.unavailable',
                    'This user cannot sign in: their account is disabled, removed or has no access to the application.'
                )}
            </Alert>
        );
    }

    return (
        <Alert
            variant={permissions.view ? 'success' : 'warning'}
            data-testid="asset-audit-user-result"
            title={
                permissions.view
                    ? t(
                          'asset_audit.test.allowed',
                          'This user can see the asset'
                      )
                    : t(
                          'asset_audit.test.refused',
                          'This user cannot see the asset'
                      )
            }
        >
            {access.admin ? (
                <p>
                    {t(
                        'asset_audit.test.admin',
                        'They are an administrator: they access every asset.'
                    )}
                </p>
            ) : null}
            {access.denials.length ? (
                <ul className="list-disc pl-5">
                    {access.denials.map(denial => (
                        <li key={denial}>{denialLabel(denial, t)}</li>
                    ))}
                </ul>
            ) : null}
            <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                {(Object.keys(permissions) as (keyof typeof permissions)[]).map(
                    permission => (
                        <li
                            key={permission}
                            className="flex items-center gap-1"
                        >
                            {permissions[permission] ? (
                                <CheckIcon
                                    className="size-4 text-success"
                                    aria-label={t(
                                        'asset_audit.test.yes',
                                        'Yes'
                                    )}
                                />
                            ) : (
                                <XIcon
                                    className="size-4 text-muted-foreground"
                                    aria-label={t('asset_audit.test.no', 'No')}
                                />
                            )}
                            {labels[permission]}
                        </li>
                    )
                )}
            </ul>
        </Alert>
    );
}
