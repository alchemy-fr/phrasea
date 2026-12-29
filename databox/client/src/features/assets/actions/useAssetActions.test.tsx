import {describe, expect, it, vi} from 'vitest';
import {renderHook} from '@testing-library/react';
import type {PropsWithChildren} from 'react';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import type {Asset} from '@/types/api';
import {AssetAuditDialog} from '@/features/assets/audit/AssetAuditDialog';
import {
    useAssetActions,
    type ActionContext,
    type ActionSurface,
    type AssetAction,
} from './useAssetActions';

const push = vi.fn();
vi.mock('next/navigation', () => ({
    useRouter: () => ({push}),
}));
const openModal = vi.hoisted(() => vi.fn());
vi.mock('@alchemy/ui/modals/ModalProvider', () => ({
    useModals: () => ({openModal}),
}));
vi.mock('@/lib/auth/AuthProvider', () => ({
    useAuth: () => ({isAuthenticated: true}),
}));
vi.mock('@/features/assets/useAssetOpener', () => ({
    useAssetOpener: () => vi.fn(),
}));
const track = vi.hoisted(() => vi.fn());
vi.mock('@/lib/analytics/events', async importOriginal => ({
    ...(await importOriginal<typeof import('@/lib/analytics/events')>()),
    track,
}));

type Caps = Partial<Asset['capabilities']>;

function asset(
    id: string,
    caps: Caps = {},
    source = true,
    similarity = false
): Asset {
    return {
        id,
        workspace: {id: 'ws', similarity},
        capabilities: {
            edit: true,
            delete: true,
            editAttributes: true,
            attributeHistory: true,
            share: true,
            ...caps,
        },
        source: source
            ? {id: `r-${id}`, file: {id: `f-${id}`, url: `https://files/${id}`}}
            : null,
    } as unknown as Asset;
}

const i18n = createI18n('en');
const queryClient = new QueryClient();
const wrapper = ({children}: PropsWithChildren) => (
    <QueryClientProvider client={queryClient}>
        <I18nextProvider i18n={i18n}>{children}</I18nextProvider>
    </QueryClientProvider>
);

function actionsOf(
    assets: Asset[],
    surface?: ActionSurface,
    context?: ActionContext
): Record<string, AssetAction> {
    const {result} = renderHook(
        () => useAssetActions(assets, {surface, context}),
        {wrapper}
    );

    return Object.fromEntries(result.current.flat().map(a => [a.id, a]));
}

describe('useAssetActions', () => {
    it('enables everything on a single asset with all capabilities', () => {
        const actions = actionsOf([asset('a')]);
        for (const id of [
            'open',
            'info',
            'download',
            'save-as',
            'open-locally',
            'edit',
            'share',
            'move',
            'copy',
            'create-story',
            'replace',
            'restore-attributes',
            'delete',
        ]) {
            expect(actions[id], id).toBeDefined();
            expect(actions[id].disabled, id).toBeFalsy();
        }
        expect(actions.download.label).toBe('Download');
        expect(actions.edit.label).toBe('Edit');
    });

    it('greys out what a single asset does not allow', () => {
        const actions = actionsOf([
            asset('a', {delete: false, editAttributes: false}, false),
        ]);
        expect(actions.delete.disabled).toBe(true);
        expect(actions.edit.disabled).toBe(true);
        expect(actions.download.disabled).toBe(true);
        expect(actions['save-as'].disabled).toBe(true);
        // Its renditions may still be opened
        expect(actions['open-locally'].disabled).toBeFalsy();
        expect(actions.share.disabled).toBeFalsy();
    });

    it('audits a single asset whose permissions the user manages, where asked to', () => {
        const managed = asset('a', {editPermissions: true});
        const audit = {audit: true};

        const action = actionsOf([managed], 'viewer', audit).audit;
        expect(action.label).toBe('Audit');
        expect(action.testId).toBe('asset-action-audit');
        openModal.mockClear();
        action.run();
        expect(openModal).toHaveBeenCalledWith(AssetAuditDialog, {
            asset: managed,
        });

        // A trashed asset is audited too
        const trashed = {...managed, deleted: true};
        expect(actionsOf([trashed], 'viewer', audit).audit).toBeDefined();

        expect(actionsOf([managed]).audit).toBeUndefined();
        expect(actionsOf([asset('b')], 'viewer', audit).audit).toBeUndefined();
        expect(
            actionsOf(
                [managed, asset('b', {editPermissions: true})],
                'viewer',
                audit
            ).audit
        ).toBeUndefined();
    });

    it('greys out single-asset actions on a selection', () => {
        const actions = actionsOf([asset('a'), asset('b')]);
        for (const id of [
            'open',
            'info',
            'save-as',
            'open-locally',
            'replace',
        ]) {
            expect(actions[id].disabled, id).toBe(true);
        }
        for (const id of [
            'download',
            'edit',
            'share',
            'move',
            'copy',
            'delete',
        ]) {
            expect(actions[id].disabled, id).toBeFalsy();
            expect(actions[id].bulk, id).toBe(true);
        }
        expect(actions.download.label).toBe('Export');
        expect(actions.edit.label).toBe('Edit attributes');
    });

    it('greys out an action one selected asset does not allow', () => {
        const actions = actionsOf([asset('a'), asset('b', {delete: false})]);
        expect(actions.delete.disabled).toBe(true);
        // Moving an asset takes the right to delete it
        expect(actions.move.disabled).toBe(true);
        expect(actions.copy.disabled).toBeFalsy();
    });

    it('greys out the export when no selected asset has a file', () => {
        const actions = actionsOf([
            asset('a', {}, false),
            asset('b', {}, false),
        ]);
        expect(actions.download.disabled).toBe(true);
        expect(
            actionsOf([asset('a', {}, false), asset('b')]).download.disabled
        ).toBeFalsy();
    });

    it('tracks the action run', () => {
        track.mockClear();
        actionsOf([asset('a')]).download.run();
        expect(track).toHaveBeenCalledWith('Asset action', 'download', {
            name: 'menu',
            value: 1,
        });

        track.mockClear();
        actionsOf([asset('a'), asset('b')], 'toolbar').move.run();
        expect(track).toHaveBeenCalledWith('Asset action', 'move', {
            name: 'toolbar',
            value: 2,
        });
    });

    it('tracks nothing until an action runs', () => {
        track.mockClear();
        actionsOf([asset('a')]);
        expect(track).not.toHaveBeenCalled();
    });

    it('offers the similarity search where the workspace computes it', () => {
        expect(actionsOf([asset('a')]).similar).toBeUndefined();

        const similar = actionsOf([asset('a', {}, true, true)]).similar;
        expect(similar.disabled).toBeFalsy();
        similar.run();
        expect(push).toHaveBeenCalledWith(
            '/assets?f=%40similar%3A%40similar+%3D+%22a%22'
        );

        expect(
            actionsOf([asset('a', {}, true, true), asset('b', {}, true, true)])
                .similar.disabled
        ).toBe(true);
        expect(
            actionsOf([asset('a', {}, true, false), asset('b', {}, true, true)])
                .similar.disabled
        ).toBe(true);
    });

    it('restores the attributes of a selection when every asset keeps its history', () => {
        openModal.mockClear();
        const assets = [asset('a'), asset('b')];
        const actions = actionsOf(assets);
        expect(actions['restore-attributes'].disabled).toBeFalsy();
        actions['restore-attributes'].run();
        expect(openModal).toHaveBeenCalledWith(
            expect.any(Function),
            expect.objectContaining({assets})
        );

        const mixed = actionsOf([
            asset('a'),
            asset('b', {attributeHistory: false}),
        ]);
        expect(mixed['restore-attributes'].disabled).toBe(true);
    });
});
