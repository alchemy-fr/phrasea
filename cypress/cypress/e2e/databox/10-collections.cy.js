/**
 * Feature 10 — Collections tree and collection management.
 */
import {apiRequest, createCollection, deleteWorkspace, seedWorkspace, uniqueName, waitForIndexed} from './lib/api';
import {dialogTab, expandTreePickerWorkspace, expandTreeWorkspace, expectToastText, login, openLeftPanelTab, routeDialog, treeCollection, treeWorkspace, visitWorkspace, waitForResults} from './lib/app';
import {databoxUrl} from '../lib/urls';

describe('Collections', () => {
    let ctx;

    before(() => {
        login();
        seedWorkspace({assets: 4, renditions: false, tags: false}).then(c => {
            ctx = c;
        });
    });

    after(() => {
        if (ctx) {
            deleteWorkspace(ctx.workspace.id);
        }
    });

    beforeEach(() => {
        cy.viewport(1400, 900);
        login();
        visitWorkspace(ctx.workspace.id);
        waitForResults(4);
        openLeftPanelTab('Navigation');
    });

    it('expands the tree and filters the results by collection', () => {
        expandTreeWorkspace(ctx.workspace.id);
        treeCollection(ctx.sport.id).scrollIntoView().should('be.visible');
        treeCollection(ctx.entertainment.id).should('exist');
        treeCollection(ctx.sport.id).find('[aria-label^="Content of"]').click();
        treeCollection(ctx.football.id).scrollIntoView().should('be.visible');

        treeCollection(ctx.football.id).contains('Football').click();
        cy.url().should('include', 'collection');
        waitForResults(2);
        treeCollection(ctx.football.id).should('have.attr', 'data-selected', 'true');

        treeWorkspace(ctx.workspace.id).contains(ctx.workspace.name).click();
        waitForResults(4);
    });

    it('searches collections by name', () => {
        // Root collections are searchable by name
        cy.get('input[placeholder="Search collections…"]').type('Entertainment');
        cy.getBySel('collection-search-result', {timeout: 20000}).contains('Entertainment').first().click();
        cy.url().should('include', 'collection');
    });

    it('creates a sub-collection from the context menu', () => {
        expandTreeWorkspace(ctx.workspace.id);
        treeCollection(ctx.entertainment.id).rightclick();
        cy.menuItem('Create sub-collection').click();
        cy.dialog().within(() => {
            cy.contains('New collection').should('be.visible');
            cy.fieldByLabel('Name').type('Archives');
            cy.contains('button', 'Create').click();
        });
        expectToastText('Collection created');
        treeCollection(ctx.entertainment.id).find('[aria-label^="Content of"]').click();
        cy.getBySel('collection-item').contains('Archives').should('be.visible');
    });

    it('renames a collection through its manage dialog', () => {
        cy.visit(`${databoxUrl}/collections/${ctx.sport.id}/manage/edit`);
        routeDialog().within(() => {
            cy.contains('Manage collection').should('be.visible');
            cy.fieldByLabel('Name').type('{selectAll}{backspace}').should('have.value', '').type('Sports');
            cy.contains('button', 'Save').click();
        });
        expectToastText('Collection saved');
        dialogTab('Info');
        routeDialog().contains('Sports').should('be.visible');
    });

    it('moves a collection to another parent', () => {
        cy.visit(`${databoxUrl}/collections/${ctx.football.id}/manage/operations`);
        routeDialog().within(() => {
            cy.contains('Move collection').should('be.visible');
            expandTreePickerWorkspace(ctx.workspace.name);
        });
        routeDialog().within(() => {
            cy.get('[data-testid=tree-picker-collection]').contains('Entertainment').click();
            cy.contains('button', 'Move').click();
        });
        expectToastText('Collection moved');
    });

    it('toggles notifications of a collection', () => {
        cy.visit(`${databoxUrl}/collections/${ctx.entertainment.id}/manage/notifications`);
        routeDialog().within(() => {
            cy.contains('Receive a notification').should('be.visible');
            cy.contains('button', 'Follow').click();
            cy.contains('button', 'Unfollow', {timeout: 20000}).should('be.visible').click();
            cy.contains('button', 'Follow', {timeout: 20000}).should('be.visible');
        });
    });

    it('deletes a collection to the trash and restores it', () => {
        expandTreeWorkspace(ctx.workspace.id);
        treeCollection(ctx.entertainment.id).rightclick();
        cy.menuItem('Delete').click();
        cy.dialog().within(() => {
            cy.contains('Delete collection').should('be.visible');
            // Destructive action: the collection name must be typed
            cy.get('input').first().type('Entertainment');
            cy.contains('button', /Delete|Confirm/).click();
        });
        expectToastText('Collection moved to trash');

        // The collection is moved to the trash asynchronously: the operations
        // tab offers "Restore" only once the API reports it deleted
        cy.waitUntil(
            () => apiRequest({path: `/collections/${ctx.entertainment.id}`}).then(c => c.deleted === true),
            {timeout: 60000, message: 'collection in trash'}
        );
        cy.visit(`${databoxUrl}/collections/${ctx.entertainment.id}/manage/operations`);
        routeDialog().within(() => {
            cy.contains('button', 'Restore').click();
        });
        cy.dialog('last').contains('button', /Restore|Confirm/).click();
        expectToastText('Collection restored');

        // Restored asynchronously too: the next tests expect its assets listed again
        cy.waitUntil(
            () => apiRequest({path: `/collections/${ctx.entertainment.id}`}).then(c => c.deleted === false),
            {timeout: 60000, message: 'collection restored'}
        );
        waitForIndexed({'workspaces[]': ctx.workspace.id}, 4);
    });

    /**
     * Creates a collection and moves it to the trash through the API, then
     * waits for the collection search to list it as deleted (both are
     * asynchronous).
     */
    function trashedCollection(prefix) {
        const name = uniqueName(prefix);

        return createCollection(ctx.workspace.id, {name}).then(c => {
            apiRequest({method: 'POST', path: '/collections/delete-multiple', body: {ids: [c.id]}});
            cy.waitUntil(
                () =>
                    apiRequest({path: '/collections', qs: {query: `${name} in:trash`}}).then(body =>
                        (body.member ?? []).some(m => m.id === c.id && m.deleted)
                    ),
                {timeout: 90000, interval: 1000, message: `collection "${name}" listed in the trash`}
            );

            return cy.wrap({id: c.id, name});
        });
    }

    const searchResult = id => cy.get(`[data-testid=collection-search-result][data-collection-id="${id}"]`, {timeout: 20000});

    // The search is debounced: until the final query is answered, the results
    // of an intermediate one are replaced, closing a menu opened on them.
    const interceptDeletedSearch = name =>
        cy.intercept({method: 'GET', pathname: '/collections', query: {query: `${name} in:all`}}).as('deletedSearch');

    it('lists the deleted collections in the collection search and restores one', () => {
        trashedCollection('Trashed').then(({id, name}) => {
            interceptDeletedSearch(name);
            cy.get('input[placeholder="Search collections…"]').type(name);
            searchResult(id).should('not.exist');
            cy.getBySel('collection-search-show-deleted').click().should('have.attr', 'aria-pressed', 'true');
            cy.wait('@deletedSearch');
            searchResult(id).find('.line-through').should('contain', name);

            searchResult(id).rightclick();
            cy.get('[role=menu]').should('be.visible');
            cy.menuItem('Restore').click();
            cy.get('[role=menu]').should('not.exist');
            cy.dialog('last').contains('button', /Restore|Confirm/).click();
            expectToastText('Collection restored');
            searchResult(id).find('.line-through').should('not.exist');
        });
    });

    it('permanently deletes a collection of the trash', () => {
        trashedCollection('Purged').then(({id, name}) => {
            interceptDeletedSearch(name);
            cy.getBySel('collection-search-show-deleted').click();
            cy.get('input[placeholder="Search collections…"]').type(name);
            cy.wait('@deletedSearch');
            searchResult(id).rightclick();
            cy.get('[role=menu]').should('be.visible');
            cy.menuItem('Delete permanently').click();
            cy.get('[role=menu]').should('not.exist');
            cy.dialog('last').within(() => {
                cy.contains('Permanently delete collection').should('be.visible');
                // Destructive action: the collection name must be typed
                cy.get('input').first().type(name);
                cy.contains('button', 'Delete permanently').click();
            });
            expectToastText('Collection permanently deleted');
            searchResult(id).should('not.exist');

            // The deletion is asynchronous: once done, a new search no longer
            // finds it, even with the deleted collections
            cy.waitUntil(
                () =>
                    apiRequest({path: `/collections/${id}`, failOnStatusCode: false}).then(
                        body => !body || !body.id
                    ),
                {timeout: 90000, interval: 1000, message: `collection "${name}" deleted`}
            );
            visitWorkspace(ctx.workspace.id);
            openLeftPanelTab('Navigation');
            cy.getBySel('collection-search-show-deleted').click();
            cy.get('input[placeholder="Search collections…"]').type(name);
            cy.contains('No match', {timeout: 20000}).should('be.visible');
            searchResult(id).should('not.exist');
        });
    });
});
