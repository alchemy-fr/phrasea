import {describe, expect, it} from 'vitest';
import type {TFunction} from 'i18next';
import {
    entityListPermissions,
    renditionPolicyPermissions,
} from './permissionDefinitions';
import {AclPermission} from './permissionTypes';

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
