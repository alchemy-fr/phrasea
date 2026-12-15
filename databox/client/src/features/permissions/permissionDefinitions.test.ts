import {describe, expect, it} from 'vitest';
import type {TFunction} from 'i18next';
import {
    assetPermissions,
    collectionPermissions,
    entityListPermissions,
    integrationPermissions,
    renditionPolicyPermissions,
    workspacePermissions,
} from './permissionDefinitions';
import {
    AclExtraPermission,
    AclPermission,
    aclMasks,
    grantMask,
    revokeMask,
} from './permissionTypes';

const t = ((_key: string, defaultValue: string) =>
    defaultValue) as unknown as TFunction;

describe('entityListPermissions', () => {
    it('offers the list management and the values management only', () => {
        expect(
            entityListPermissions(t).map(d => [d.type, d.key, d.label])
        ).toEqual([
            ['mask', AclPermission.OPERATOR, 'Manage the list'],
            ['mask', AclPermission.EDIT, 'Manage values'],
        ]);
    });
});

describe('discussion permissions', () => {
    it.each([
        ['workspace', workspacePermissions],
        ['collection', collectionPermissions],
        ['asset', assetPermissions],
    ])('are granted as extra permissions on a %s', (_, definitions) => {
        expect(
            definitions(t)
                .filter(
                    d =>
                        d.type === 'extra' &&
                        [
                            AclExtraPermission.DISCUSSION_READ,
                            AclExtraPermission.DISCUSSION_POST,
                        ].includes(d.key as AclExtraPermission)
                )
                .map(d => [d.key, d.label])
        ).toEqual([
            [AclExtraPermission.DISCUSSION_READ, 'Read discussions'],
            [AclExtraPermission.DISCUSSION_POST, 'Post in discussions'],
        ]);
    });

    it('do not overlap the instance capabilities', () => {
        expect(AclExtraPermission.DISCUSSION_READ).toBe(10);
        expect(AclExtraPermission.DISCUSSION_POST).toBe(11);
    });
});

describe('renditionPolicyPermissions', () => {
    it('grants viewing and sharing the renditions of a private policy', () => {
        expect(renditionPolicyPermissions(t, false).map(d => d.key)).toEqual([
            AclPermission.CHILD_VIEW,
            AclPermission.CHILD_SHARE,
            AclPermission.CHILD_EDIT,
        ]);
    });

    it('only grants editing the renditions of a public policy', () => {
        expect(renditionPolicyPermissions(t, true).map(d => d.key)).toEqual([
            AclPermission.CHILD_EDIT,
        ]);
    });
});

describe('integrationPermissions', () => {
    it('grants using and interacting with a private integration', () => {
        expect(integrationPermissions(t, false).map(d => d.key)).toEqual([
            AclPermission.VIEW,
            AclPermission.EDIT,
            AclPermission.CHILD_VIEW,
            AclPermission.CHILD_EDIT,
        ]);
    });

    it('only grants interacting with a public integration, usable by everyone', () => {
        expect(integrationPermissions(t, true).map(d => d.key)).toEqual([
            AclPermission.VIEW,
            AclPermission.EDIT,
            AclPermission.CHILD_EDIT,
        ]);
    });

    it('grants using a private integration along with interacting', () => {
        const interact = integrationPermissions(t, false).find(
            d => d.key === AclPermission.CHILD_EDIT
        );
        expect(interact?.type === 'mask' && interact.implies).toEqual([
            AclPermission.CHILD_VIEW,
        ]);
        expect(
            grantMask(
                aclMasks.VIEW,
                AclPermission.CHILD_EDIT,
                interact?.type === 'mask' ? interact.implies : undefined
            )
        ).toBe(aclMasks.VIEW | aclMasks.CHILD_EDIT | aclMasks.CHILD_VIEW);
    });

    it('implies nothing on a public integration', () => {
        const interact = integrationPermissions(t, true).find(
            d => d.key === AclPermission.CHILD_EDIT
        );
        expect(interact?.type === 'mask' && interact.implies).toBeUndefined();
    });

    it('revokes interacting with a private integration along with using', () => {
        expect(
            revokeMask(
                aclMasks.VIEW | aclMasks.CHILD_VIEW | aclMasks.CHILD_EDIT,
                AclPermission.CHILD_VIEW,
                integrationPermissions(t, false)
            )
        ).toBe(aclMasks.VIEW);
    });

    it('keeps using a private integration when revoking interacting', () => {
        expect(
            revokeMask(
                aclMasks.VIEW | aclMasks.CHILD_VIEW | aclMasks.CHILD_EDIT,
                AclPermission.CHILD_EDIT,
                integrationPermissions(t, false)
            )
        ).toBe(aclMasks.VIEW | aclMasks.CHILD_VIEW);
    });
});
