import type {TFunction} from 'i18next';
import {
    AclExtraPermission,
    AclPermission,
    PermissionDefinition,
} from './permissionTypes';

const mask = (
    key: AclPermission,
    label: string,
    description?: string,
    implies?: AclPermission[]
): PermissionDefinition => ({type: 'mask', key, label, description, implies});
const extra = (
    key: AclExtraPermission,
    label: string,
    description?: string
): PermissionDefinition => ({type: 'extra', key, label, description});

export function genericPermissions(t: TFunction): PermissionDefinition[] {
    return [
        mask(AclPermission.VIEW, t('acl.permission.view', 'View')),
        mask(AclPermission.EDIT, t('acl.permission.edit', 'Edit')),
        mask(AclPermission.DELETE, t('acl.permission.delete', 'Delete')),
        mask(AclPermission.OPERATOR, t('acl.permission.operator', 'Operator')),
        mask(AclPermission.OWNER, t('acl.permission.owner', 'Owner')),
        extra(
            AclExtraPermission.EDIT_PERMISSIONS,
            t('acl.permission.edit_permissions', 'Edit permissions')
        ),
    ];
}

/**
 * Only checked when the discussion mode of the workspace is "restricted".
 */
function discussionPermissions(t: TFunction): PermissionDefinition[] {
    return [
        extra(
            AclExtraPermission.DISCUSSION_READ,
            t('acl.discussion.read', 'Read discussions'),
            t(
                'acl.discussion.read_desc',
                'Allows reading the discussions of the assets when the discussion mode of the workspace is "Restricted".'
            )
        ),
        extra(
            AclExtraPermission.DISCUSSION_POST,
            t('acl.discussion.post', 'Post in discussions'),
            t(
                'acl.discussion.post_desc',
                'Allows posting in the discussions of the assets when the discussion mode of the workspace is "Restricted". Posting also requires reading.'
            )
        ),
    ];
}

export function assetPermissions(t: TFunction): PermissionDefinition[] {
    return [
        mask(
            AclPermission.VIEW,
            t('acl.asset.view', 'View'),
            t(
                'acl.asset.view_desc',
                'Allows viewing this asset, but not necessarily its collection.'
            )
        ),
        mask(
            AclPermission.EDIT,
            t('acl.asset.edit', 'Edit attributes'),
            t('acl.asset.edit_desc', 'Allows editing the asset attributes.')
        ),
        mask(
            AclPermission.OPERATOR,
            t('acl.asset.operator', 'Manage'),
            t(
                'acl.asset.operator_desc',
                'Management actions: rename, move, copy, replace the source file, manage renditions.'
            )
        ),
        extra(
            AclExtraPermission.EDIT_PERMISSIONS,
            t('acl.asset.edit_permissions', 'Edit permissions / privacy')
        ),
        mask(AclPermission.DELETE, t('acl.asset.delete', 'Delete')),
        mask(
            AclPermission.OWNER,
            t('acl.asset.owner', 'Owner'),
            t('acl.asset.owner_desc', 'Full control over this asset.')
        ),
        ...discussionPermissions(t),
    ];
}

function childPermissions(t: TFunction, scope: string): PermissionDefinition[] {
    return [
        mask(
            AclPermission.CHILD_SHARE,
            t('acl.child.share', 'Share assets'),
            t(
                'acl.child.share_desc',
                'Allows sharing assets in this {{scope}}.',
                {scope}
            )
        ),
        mask(AclPermission.CHILD_VIEW, t('acl.child.view', 'View assets')),
        mask(
            AclPermission.CHILD_CREATE,
            t('acl.child.create', 'Create assets')
        ),
        mask(
            AclPermission.CHILD_EDIT,
            t('acl.child.edit', 'Edit asset attributes')
        ),
        mask(
            AclPermission.CHILD_OPERATOR,
            t('acl.child.operator', 'Manage assets')
        ),
        mask(
            AclPermission.CHILD_DELETE,
            t('acl.child.delete', 'Delete assets')
        ),
        mask(
            AclPermission.CHILD_OWNER,
            t('acl.child.owner', 'Owner of assets')
        ),
        extra(
            AclExtraPermission.QUARANTINE,
            t('acl.child.quarantine', 'View quarantined')
        ),
        extra(
            AclExtraPermission.QUARANTINE_BY_PASS,
            t('acl.child.quarantine_bypass', 'Bypass quarantine')
        ),
        ...discussionPermissions(t),
    ];
}

export function workspacePermissions(t: TFunction): PermissionDefinition[] {
    return [
        mask(
            AclPermission.VIEW,
            t('acl.workspace.view', 'Access'),
            t(
                'acl.workspace.view_desc',
                'Minimum permission to access the workspace (or mark it public).'
            )
        ),
        mask(
            AclPermission.CREATE,
            t('acl.workspace.create', 'Create collections')
        ),
        mask(
            AclPermission.EDIT,
            t('acl.workspace.edit', 'Manage'),
            t(
                'acl.workspace.edit_desc',
                'Manage the workspace settings (title, locales, entities, renditions, attributes).'
            )
        ),
        mask(AclPermission.DELETE, t('acl.workspace.delete', 'Delete')),
        mask(AclPermission.OWNER, t('acl.workspace.owner', 'Owner')),
        extra(
            AclExtraPermission.EDIT_PERMISSIONS,
            t('acl.workspace.edit_permissions', 'Edit permissions')
        ),
        ...childPermissions(t, t('acl.scope.workspace', 'workspace')),
    ];
}

export function collectionPermissions(t: TFunction): PermissionDefinition[] {
    return [
        mask(AclPermission.VIEW, t('acl.collection.view', 'View')),
        mask(
            AclPermission.CREATE,
            t('acl.collection.create', 'Create collections')
        ),
        mask(AclPermission.EDIT, t('acl.collection.edit', 'Manage collection')),
        extra(
            AclExtraPermission.EDIT_PERMISSIONS,
            t(
                'acl.collection.edit_permissions',
                'Manage permissions of owned content'
            )
        ),
        mask(AclPermission.DELETE, t('acl.collection.delete', 'Delete')),
        mask(AclPermission.OWNER, t('acl.collection.owner', 'Owner')),
        ...childPermissions(t, t('acl.scope.collection', 'collection')),
    ];
}

/**
 * Using (reading the data) and interacting are checked against the CHILD_VIEW
 * and CHILD_EDIT bits. A public integration is usable by everyone: only
 * viewing, editing and interacting are granted.
 */
export function integrationPermissions(
    t: TFunction,
    isPublic: boolean
): PermissionDefinition[] {
    const interact = mask(
        AclPermission.CHILD_EDIT,
        t('acl.integration.interact', 'Interact'),
        t(
            'acl.integration.interact_desc',
            'Run the integration, e.g. from the asset panels or a workflow.'
        ),
        // Interacting without reading the data of the integration is useless
        isPublic ? undefined : [AclPermission.CHILD_VIEW]
    );

    return [
        mask(AclPermission.VIEW, t('acl.permission.view', 'View')),
        mask(AclPermission.EDIT, t('acl.permission.edit', 'Edit')),
        ...(isPublic
            ? []
            : [
                  mask(
                      AclPermission.CHILD_VIEW,
                      t('acl.integration.use', 'Use'),
                      t(
                          'acl.integration.use_desc',
                          'Read the data of the integration.'
                      )
                  ),
              ]),
        interact,
    ];
}

/**
 * Rights on a list, on top of the workspace membership: OPERATOR implies
 * the values management (EDIT).
 */
export function entityListPermissions(t: TFunction): PermissionDefinition[] {
    return [
        mask(
            AclPermission.OPERATOR,
            t('acl.entity_list.operator', 'Manage the list'),
            t(
                'acl.entity_list.operator_desc',
                'Edit the list properties and its values'
            )
        ),
        mask(
            AclPermission.EDIT,
            t('acl.entity_list.edit', 'Manage values'),
            t(
                'acl.entity_list.edit_desc',
                'Add, edit, approve, merge, import, export and delete values'
            )
        ),
    ];
}

/**
 * A public policy is visible to everyone: only editing is granted. A
 * private one grants viewing as well.
 */
export function attributePolicyPermissions(
    t: TFunction,
    isPublic: boolean
): PermissionDefinition[] {
    const edit = mask(
        AclPermission.EDIT,
        t('acl.attribute_policy.edit', 'Edit'),
        t(
            'acl.attribute_policy.edit_desc',
            'Edit the values of the attributes of this policy.'
        )
    );

    return isPublic
        ? [edit]
        : [
              mask(
                  AclPermission.VIEW,
                  t('acl.attribute_policy.view', 'View'),
                  t(
                      'acl.attribute_policy.view_desc',
                      'View the values of the attributes of this policy.'
                  )
              ),
              edit,
          ];
}

/**
 * The renditions of the policy are checked against the CHILD_* bits. As for
 * {@link attributePolicyPermissions}, a public policy only grants editing: its
 * renditions are visible and shareable by everyone. A private one grants
 * viewing and sharing (share links, Expose publications) as well.
 */
export function renditionPolicyPermissions(
    t: TFunction,
    isPublic: boolean
): PermissionDefinition[] {
    const edit = mask(
        AclPermission.CHILD_EDIT,
        t('acl.rendition_policy.edit', 'Edit'),
        t(
            'acl.rendition_policy.edit_desc',
            'Edit the renditions of this policy.'
        )
    );

    return isPublic
        ? [edit]
        : [
              mask(
                  AclPermission.CHILD_VIEW,
                  t('acl.rendition_policy.view', 'View'),
                  t(
                      'acl.rendition_policy.view_desc',
                      'View the renditions of this policy.'
                  )
              ),
              mask(
                  AclPermission.CHILD_SHARE,
                  t('acl.rendition_policy.share', 'Share'),
                  t(
                      'acl.rendition_policy.share_desc',
                      'Share the renditions of this policy in share links and Expose publications.'
                  )
              ),
              edit,
          ];
}
