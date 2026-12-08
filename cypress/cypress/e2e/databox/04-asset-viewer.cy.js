/**
 * Feature 4 — Asset viewer: routed full-screen view, side panel sections,
 * navigation between results, keyboard shortcuts.
 */
import {apiRequest, deleteWorkspace, seedWorkspace, uploadAssetFromFixture, waitForAsset, waitForIndexed} from './lib/api';
import {assetItem, login, openAsset, openAssetEditor, search, visitWorkspace, waitForResults} from './lib/app';
import {databoxUrl} from '../lib/urls';

describe('Asset viewer', () => {
    let ctx;
    let image;

    before(() => {
        login();
        seedWorkspace({assets: 3, waitIndexed: false})
            .then(c => {
                ctx = c;

                return uploadAssetFromFixture(ctx.workspace.id, 'e2e-image.png', {
                    name: 'E2E Image',
                    collection: `/collections/${ctx.sport.id}`,
                });
            })
            .then(a => {
                image = a;

                return waitForAsset(image.id, asset => !!asset.source && !!asset.thumbnail, 'renditions of the uploaded image');
            })
            .then(() => waitForIndexed({'workspaces[]': ctx.workspace.id}, 4));
    });

    after(() => {
        if (ctx) {
            deleteWorkspace(ctx.workspace.id);
        }
        resetPanelTabs();
    });

    beforeEach(() => {
        cy.viewport(1400, 900);
        login();
    });

    it('opens an asset in the viewer with a shareable URL', () => {
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        openAsset('E2E Image');
        cy.url().should('match', new RegExp(`/assets/${image.id}/`));
        cy.getBySel('asset-view').within(() => {
            cy.contains('E2E Image').should('be.visible');
            cy.get('img').should('be.visible');
        });
    });

    it('keeps the top bar, names the page and gets back to the last search', () => {
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        search('Image');
        waitForResults(1);
        openAsset('E2E Image');
        // The first row never goes away: user menu and the way back
        cy.getBySel('topbar').should('be.visible');
        cy.getBySel('user-menu').should('be.visible');
        cy.getBySel('page-title').should('have.text', 'E2E Image');
        cy.getBySel('trail-root').should('have.attr', 'href').and('include', 'q=Image');
        cy.getBySel('trail-root').click();
        cy.getBySel('asset-view').should('not.exist');
        cy.url().should('include', 'q=Image').and('include', encodeURIComponent(ctx.workspace.id));
        cy.getBySel('search-input').should('have.value', 'Image');
        waitForResults(1);
    });

    it('closes the viewer back to the search it was opened from', () => {
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        // A first round trip from another search must not be remembered
        openAsset('Bravo');
        // Search screen loaded with the page
        closeViewerFromCache(() => cy.getBySel('asset-view').find('[aria-label="Close"]').click());

        search('Charlie');
        waitForResults(1);
        // Search screen pushed by the search: the viewer prefetches it in full
        cy.intercept(
            {
                method: 'GET',
                hostname: new URL(databoxUrl).hostname,
                pathname: '/assets',
                query: {q: 'Charlie'},
                headers: {rsc: '1'},
            },
            req => {
                if (!isPrefetchRequest(req)) {
                    req.alias = 'searchScreenPrefetch';
                }
            }
        );
        openAsset('Charlie');
        cy.wait('@searchScreenPrefetch');
        closeViewerFromCache(() => cy.getBySel('asset-view').find('[aria-label="Close"]').click());
        cy.url().should('include', 'q=Charlie');
        cy.getBySel('search-input').should('have.value', 'Charlie');
        waitForResults(1);
        assetItem('Charlie').should('be.visible');
    });

    it('shows the side panel sections', () => {
        cy.visit(`${databoxUrl}/assets/${image.id}/_`);
        cy.getBySel('asset-view', {timeout: 30000}).within(() => {
            cy.contains('button', 'Attributes').should('be.visible');
            cy.contains('button', 'Information').click();
            cy.contains('Workspace').should('be.visible');
            cy.contains(ctx.workspace.name).should('be.visible');
            cy.contains('button', 'Collections').click();
            cy.contains('Sport').should('be.visible');
            cy.contains('button', 'Attachments').scrollIntoView().should('be.visible');
            cy.contains('[role=tab]', 'Discussion').should('be.visible');
        });
    });

    it('hides and shows the side panel', () => {
        cy.visit(`${databoxUrl}/assets/${image.id}/_`);
        cy.getBySel('asset-view', {timeout: 30000}).within(() => {
            cy.get('[aria-label="Hide panel"]').click();
            cy.contains('button', 'Attributes').should('not.be.visible');
            cy.get('[aria-label="Show panel"]').click();
            cy.contains('button', 'Attributes').should('be.visible');
        });
    });

    it('opens a tab of the side panel and resizes it', () => {
        cy.visit(`${databoxUrl}/assets/${image.id}/_#panel=renditions`);
        cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');
        cy.getBySel('asset-panel-tab-renditions').should('be.visible');
        cy.contains('Create custom rendition').should('be.visible');

        // Drag the handle to the left: the panel gets wider
        cy.getBySel('asset-panel').invoke('outerWidth').should('be.lessThan', 500);
        cy.get('[data-testid=asset-view] [data-resize-handle]')
            .trigger('pointerdown', {pointerId: 1, force: true})
            .trigger('pointermove', {pointerId: 1, clientX: 700, force: true})
            .trigger('pointerup', {pointerId: 1, force: true});
        cy.getBySel('asset-panel').invoke('outerWidth').should('be.greaterThan', 600);
    });

    it('resizes the editor on its own and keeps the overflow menu afterwards', () => {
        cy.visit(`${databoxUrl}/assets/${image.id}/_`);
        cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');

        const drag = clientX =>
            cy
                .get('[data-testid=asset-view] [data-resize-handle]')
                .trigger('pointerdown', {pointerId: 1, force: true})
                .trigger('pointermove', {pointerId: 1, clientX, force: true})
                .trigger('pointerup', {pointerId: 1, force: true});

        // The tabs do not all fit: the rest is under the "…" menu
        drag(900);
        cy.getBySel('asset-panel').invoke('outerWidth').should('be.closeTo', 500, 20);
        cy.getBySel('asset-panel-more').should('be.visible');

        // The editor has a width of its own
        openAssetEditor();
        drag(700);
        cy.getBySel('asset-panel').invoke('outerWidth').should('be.closeTo', 700, 20);

        // Closing it comes back to the width of the tabs, "…" included
        cy.getBySel('asset-panel-edit-close').click();
        cy.getBySel('asset-panel').invoke('outerWidth').should('be.closeTo', 500, 20);
        cy.getBySel('asset-panel-more').should('be.visible').click();
        cy.get('[role=menuitem]').should('have.length.greaterThan', 0);
        cy.get('body').type('{esc}');
    });

    it('reorders the tabs of the side panel and keeps the order', () => {
        const tabOrder = expected =>
            cy.get('[data-testid=asset-view] [role=tab]').should($tabs => {
                expect([...$tabs].slice(0, expected.length).map(el => el.textContent.trim())).to.deep.equal(expected);
            });

        resetPanelTabs();
        cy.visit(`${databoxUrl}/assets/${image.id}/_`);
        cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');
        tabOrder(['Info', 'Discussion']);

        cy.getBySel('asset-panel-more').click();
        cy.getBySel('asset-panel-reorder-tabs').click();
        cy.dialog().within(() => {
            // Keyboard drag of dnd-kit: pick up, move up, drop
            cy.get('[data-tab-id=discussion] button').focus().type(' ');
            cy.focused().type('{uparrow}');
            cy.focused().type(' ');
            cy.get('[data-tab-id]').first().should('have.attr', 'data-tab-id', 'discussion');
            cy.contains('button', 'Save').click();
        });
        tabOrder(['Discussion', 'Info']);

        // Saved in the preferences
        cy.reload();
        cy.getBySel('asset-view', {timeout: 30000}).should('be.visible');
        tabOrder(['Discussion', 'Info']);
        resetPanelTabs();
    });

    it('navigates to the previous / next result with buttons and arrow keys', () => {
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        // Follow the order of the results list
        cy.getBySel('asset-item').then($items => {
            const names = $items.toArray().map(el => el.querySelector('[data-testid=asset-item-title]').textContent.trim());
            openAsset(names[0]);
            cy.getBySel('asset-view-title').should('have.text', names[0]);
            cy.get('[aria-label="Next"]').click();
            cy.getBySel('asset-view-title').should('have.text', names[1]);
            cy.get('body').type('{rightarrow}');
            cy.getBySel('asset-view-title').should('have.text', names[2]);
            cy.get('body').type('{leftarrow}');
            cy.getBySel('asset-view-title').should('have.text', names[1]);
            cy.get('[aria-label="Previous"]').click();
            cy.getBySel('asset-view-title').should('have.text', names[0]);
        });
    });

    it('closes the viewer with Escape and gets back to the results', () => {
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        openAsset('Bravo');
        closeViewerFromCache(() => cy.get('body').type('{esc}'));
        cy.url().should('include', '/assets');
        assetItem('Bravo').should('be.visible');
    });

    it('opens an asset from a notification link and closes it', () => {
        cy.visit(`${databoxUrl}/notification-uri?uri=${encodeURIComponent(`/assets/${image.id}#discussion-x`)}`);
        cy.location('pathname').should('eq', `/assets/${image.id}/_`);
        cy.location('hash').should('eq', '#discussion-x');
        cy.getBySel('asset-view', {timeout: 30000}).within(() => {
            cy.contains('[role=tab]', 'Discussion').should('have.attr', 'aria-selected', 'true');
        });
        // Search screen loaded with the page, behind the viewer
        waitForResults();
        cy.getBySel('asset-view').find('[aria-label="Close"]').click();
        cy.getBySel('asset-view').should('not.exist');
        cy.location('pathname').should('eq', '/assets');
        waitForResults();
        // The notification link is not replayed: the viewer stays closed
        cy.getBySel('asset-view').should('not.exist');
        cy.location('pathname').should('eq', '/assets');
    });

    it('opens the viewer from a direct link when not authenticated on a private asset', () => {
        Cypress.session.clearCurrentSessionData();
        cy.visit(`${databoxUrl}/assets/${image.id}/_`);
        cy.contains(/Asset not found|Sign in/, {timeout: 30000}).should('be.visible');
    });
});

/**
 * Closes the viewer with `close` and checks that the search screen comes back
 * from the client router cache: a request for its RSC payload would hold the
 * viewer on screen for a server round trip, behind the navigation progress
 * bar. Prefetches (a link in view) do not count, nor the requests sent before
 * the close: the full prefetch of the screen the viewer closes to, sent when
 * it mounts, carries no prefetch header.
 */
function closeViewerFromCache(close) {
    const requests = [];
    let closing = false;
    cy.intercept(
        {
            method: 'GET',
            hostname: new URL(databoxUrl).hostname,
            pathname: '/assets',
            headers: {rsc: '1'},
        },
        req => {
            if (closing && !isPrefetchRequest(req)) {
                requests.push(req.url);
            }
        }
    ).as('searchScreenRsc');
    cy.then(() => {
        closing = true;
    });
    close();
    cy.getBySel('asset-view').should('not.exist');
    cy.then(() => {
        expect(requests, 'RSC requests for the search screen').to.be.empty;
    });
}

/**
 * Prefetch of a link in view. A full prefetch (`router.prefetch` with
 * `kind: full`) carries no such header: it looks like a navigation.
 */
function isPrefetchRequest(req) {
    return !!req.headers['next-router-prefetch'] || !!req.headers['next-router-segment-prefetch'];
}

function resetPanelTabs() {
    apiRequest({
        method: 'PUT',
        path: '/preferences',
        body: {name: 'assetPanelTabs', value: null},
    });
}
