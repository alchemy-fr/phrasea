/**
 * UI helpers for the Next.js Databox client.
 */
import {adminPassword, adminUsername, databoxClientId, databoxUrl, keycloakUrl} from '../../lib/urls';
import {validateStoredSession} from '../../lib/session';
import {animationsOver} from '../../../support/animations';

export const assetsUrl = () => `${databoxUrl}/assets`;

export function loginThroughKeycloak(username = adminUsername, password = adminPassword) {
    cy.origin(keycloakUrl, {args: {username, password}}, ({username, password}) => {
        cy.get('#username').type(username);
        cy.get('#password').type(password, {log: false});
        cy.contains('Sign In').click();
    });
}

/**
 * Logs in once per user and caches the session (localStorage of the app +
 * Keycloak cookies) across specs. A restored session is checked without
 * loading the app: the test loads it right after.
 */
export function login(username = adminUsername, password = adminPassword) {
    cy.session(
        ['databox', username],
        () => {
            cy.visit(assetsUrl());
            cy.getBySel('sign-in').click();
            loginThroughKeycloak(username, password);
            cy.getBySel('user-menu', {timeout: 30000}).should('exist');
        },
        {
            cacheAcrossSpecs: true,
            validate: () => validateStoredSession(databoxUrl, 'dbx.auth', databoxClientId),
        }
    );
}

export function visitAssets(query = {}) {
    const qs = new URLSearchParams(query).toString();
    cy.visit(`${assetsUrl()}${qs ? `?${qs}` : ''}`);
    cy.getBySel('search-input').should('exist');
}

/**
 * Opens the search screen restricted to a workspace (built-in `@workspace`
 * condition) so that each spec only sees its own data.
 */
export function visitWorkspace(workspaceId, extra = {}) {
    visitAssets({
        f: `@workspace:@workspace = "${workspaceId}"`,
        ...extra,
    });
}

export function search(text) {
    cy.getBySel('search-input').clear();
    if (text) {
        cy.getBySel('search-input').type(text);
    }
    cy.getBySel('search-submit').click();
}

export function assetItems() {
    return cy.getBySel('asset-item');
}

export function assetItem(name) {
    return cy.getBySel('asset-item').contains(name).closest('[data-testid=asset-item]');
}

export function waitForResults(count) {
    if (count === undefined) {
        return cy.getBySel('asset-item', {timeout: 30000}).should('have.length.greaterThan', 0);
    }

    return cy.getBySel('asset-item', {timeout: 30000}).should('have.length', count);
}

export function openLeftPanelTab(tab) {
    cy.getBySel('left-panel').then($panel => {
        if ($panel.length === 0) {
            cy.getBySel('toggle-left-panel').click();
        }
    });
    cy.getBySel('left-panel').find(`[role=tab][aria-label="${tab}"]`).click();
}

export function treeWorkspace(workspaceId) {
    return cy.get(`[data-testid=workspace-item][data-workspace-id="${workspaceId}"]`);
}

export function expandTreeWorkspace(workspaceId) {
    treeWorkspace(workspaceId).then($ws => {
        const collapsed = '[aria-label^="Content of"][aria-expanded=false]';
        if ($ws.find(collapsed).length) {
            cy.wrap($ws).find(collapsed).click();
        }
    });
}

export function treeCollection(collectionId) {
    return cy.get(`[data-testid=collection-item][data-collection-id="${collectionId}"]`);
}

export function openAssetContextMenu(name) {
    assetItem(name).rightclick();
    cy.get('[role=menu]').should('be.visible');
}

export function openAsset(name) {
    assetItem(name).dblclick();
    cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');
}

/**
 * The routed dialog once its data is loaded: the dialog content remounts when
 * the entity resolves, a `.within()` taken before that would query a detached
 * element.
 */
export function routeDialog() {
    cy.getBySel('route-dialog', {timeout: 30000}).should('be.visible');
    cy.get('[data-testid=route-dialog] .animate-pulse', {timeout: 30000}).should('not.exist');

    // Routed dialogs can stack (e.g. a workflow opened from the asset dialog):
    // the top-most one is the last in the DOM. A dialog still playing its
    // enter animation moves under the pointer and can lose keystrokes.
    return cy.getBySel('route-dialog').last().should('be.visible').and(animationsOver);
}

/**
 * The asset view, once its asset is loaded. The tabs of the side panel hold
 * everything the manage dialog used to (see `AssetPanel`).
 */
export function assetView() {
    cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');

    return cy.getBySel('asset-view');
}

/** Opens the asset view of an asset, on a given side panel tab */
export function visitAssetView(assetId, tab) {
    cy.visit(`${databoxUrl}/assets/${assetId}/_${tab ? `#panel=${tab}` : ''}`);

    return assetView();
}

/**
 * Clicks a tab of the asset view side panel, wherever it sits: the row only
 * shows the tabs that fit on one line, the others are in the "…" menu.
 */
export function assetPanelTab(title) {
    cy.getBySel('asset-view')
        .find('[role=tab]')
        .then($tabs => {
            const shown = $tabs.filter((_, el) => el.textContent.trim() === title);
            if (shown.length > 0) {
                cy.wrap(shown).click();
            } else {
                // A menu that just closed still holds the pointer events,
                // and clicking the trigger while it is still there would
                // only close it again
                cy.get('body').should('not.have.css', 'pointer-events', 'none');
                cy.get('[role=menu]').should('not.exist');
                cy.getBySel('asset-panel-more').click();
                cy.get('[role=menu]').should('be.visible');
                cy.menuItem(title).click();
            }
        });
}

/** Turns the edit mode of the side panel on from the viewer toolbar */
export function openAssetEditor() {
    cy.getBySel('asset-action-edit').click();

    return cy.getBySel('asset-panel-edit').should('be.visible');
}

export function dialogTab(title) {
    // The top-most modal layer is the only one receiving pointer events
    routeDialog().should('have.css', 'pointer-events', 'auto');
    // The tabs of a manage dialog are a menu on the left, and only appear
    // once the entity has loaded; `contains(selector, text)` yields the tab
    // itself, not the element holding the label.
    cy.getBySel('route-dialog').last().find('[role=tab]').should('exist');
    cy.getBySel('route-dialog').last().contains('[role=tab]', title).click();
}

export function openSettingsMenu() {
    cy.getBySel('settings-menu').click();
    cy.get('[role=menu]').should('be.visible');
}

export function expectToast(text) {
    cy.get('[data-sonner-toast], [data-sonner-toaster]', {timeout: 20000}).contains(text).should('exist');
}

export function pickTreeNode(kind, label) {
    // kind: 'workspace' | 'collection'
    cy.get(`[data-testid=tree-picker-${kind}]`).contains(label).click();
}

/**
 * Expands a workspace of a CollectionTreePicker so that its collections load.
 */
export function expandTreePickerWorkspace(label) {
    const chevron = () =>
        cy
            .get('[data-testid=tree-picker-workspace]')
            .contains(label)
            .closest('[data-testid=tree-picker-workspace]')
            .parent()
            .find('button')
            .first();
    chevron().click();
    // A click landing before the picker is ready is lost: click again if no
    // collection showed up within a second
    const started = Date.now();
    const clickAgainIfNone = () =>
        cy.document({log: false}).then(doc => {
            if (doc.querySelectorAll('[data-testid=tree-picker-collection]').length > 0) {
                return;
            }
            if (Date.now() - started >= 1000) {
                chevron().click();

                return;
            }
            cy.wait(100, {log: false});
            clickAgainIfNone();
        });
    clickAgainIfNone();
    cy.get('[data-testid=tree-picker-collection]', {timeout: 20000}).should('exist');
}

/**
 * Asserts a toast (Sonner) with the given text/regexp shows up. Toasts live
 * outside the modal dialogs: query them directly.
 */
export function expectToastText(text) {
    const re = text instanceof RegExp ? text : new RegExp(text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

    return cy.get('[data-sonner-toast]', {timeout: 30000}).should($toasts => {
        expect($toasts.text(), 'toast').to.match(re);
    });
}

/**
 * Adds a sort criterion from the "Add a sort…" picker of the open sort
 * editor: only the built-in attributes are listed as rows up front.
 */
export function addSort(label) {
    cy.contains('[role=dialog]', 'Sort by').within(() => {
        cy.contains('[role=combobox]', 'Add a sort…').click();
    });
    cy.get('[cmdk-input]').type(label);
    cy.contains('[cmdk-item]', label, {timeout: 20000}).click();
}
