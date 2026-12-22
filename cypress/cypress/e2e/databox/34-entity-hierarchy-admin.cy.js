/**
 * Feature 34 — Administration of an entity hierarchy: moving and reordering
 * the nodes of the tree, empty levels, importing an indented hierarchy,
 * binding an attribute to levels, and flattening the list.
 */
import {
    apiRequest,
    createAttributeDefinition,
    createAttributeEntity,
    createEntityList,
    deleteWorkspace,
    iri,
    seedWorkspace,
} from './lib/api';
import {expectToastText, login, routeDialog} from './lib/app';
import {databoxUrl} from '../lib/urls';

describe('Entity hierarchy administration', () => {
    let ctx;

    /**
     * Places: Europe   ─ France ─ Paris
     *         Asia     ─ Japan
     *         Americas ─ Canada, Brazil
     * An asset holds Paris in its City attribute.
     */
    before(() => {
        login();
        seedWorkspace({assets: 1, renditions: false, tags: false})
            .then(c => {
                ctx = c;
                ctx.e = {};

                return createEntityList(ctx.workspace.id, {name: 'Places'});
            })
            .then(list => {
                ctx.list = list;

                return apiRequest({method: 'PATCH', path: `/entity-lists/${list.id}`, body: {isHierarchy: true}});
            })
            .then(() => {
                const node = (key, value, parentKey) =>
                    createAttributeEntity(ctx.list.id, {
                        value,
                        ...(parentKey ? {parent: iri('attribute-entities', ctx.e[parentKey].id)} : {}),
                    }).then(entity => {
                        ctx.e[key] = entity;
                    });

                return node('europe', 'Europe')
                    .then(() => node('france', 'France', 'europe'))
                    .then(() => node('paris', 'Paris', 'france'))
                    .then(() => node('asia', 'Asia'))
                    .then(() => node('japan', 'Japan', 'asia'))
                    .then(() => node('americas', 'Americas'))
                    .then(() => node('canada', 'Canada', 'americas'))
                    .then(() => node('brazil', 'Brazil', 'americas'));
            })
            .then(() =>
                createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {
                    name: 'City',
                    type: 'entity',
                    entityList: iri('entity-lists', ctx.list.id),
                })
            )
            .then(def =>
                apiRequest({
                    method: 'POST',
                    path: '/attributes/batch-update',
                    body: {
                        assets: [ctx.assets[0].id],
                        workspaceId: ctx.workspace.id,
                        actions: [{action: 'set', definitionId: def.id, value: ctx.e.paris.id}],
                    },
                })
            )
            // The impact of a move counts the attribute values from the search index, fed asynchronously
            .then(() =>
                cy.waitUntil(
                    () =>
                        apiRequest({path: `/attribute-entities/${ctx.e.france.id}/hierarchy-impact`}).then(
                            body => body.attributeCount === 1
                        ),
                    {timeout: 60000, interval: 500, message: 'City value of the asset indexed'}
                )
            );
    });

    after(() => {
        if (ctx) {
            deleteWorkspace(ctx.workspace.id);
        }
    });

    beforeEach(() => {
        cy.viewport(1400, 900);
        login();
    });

    const childrenOf = parentKey =>
        apiRequest({path: '/attribute-entities', qs: {parent: ctx.e[parentKey].id, limit: 50}}).then(body => body.member ?? []);
    /** The entities of a level named so (listed from the database, not searched) */
    const entitiesAtDepth = (depth, value) =>
        apiRequest({path: '/attribute-entities', qs: {list: ctx.list.id, depth, limit: 100}}).then(body =>
            (body.member ?? []).filter(e => e.value === value)
        );

    const visitTree = () => {
        cy.visit(`${databoxUrl}/workspaces/${ctx.workspace.id}/manage/entities/${ctx.list.id}/manage`);
        routeDialog();
        cy.getBySel('entity-tree', {timeout: 30000}).should('contain', 'Europe');
    };
    const treeNode = text => cy.getBySel('entity-tree').contains('[data-testid=entity-tree-node]', text);
    const expand = text => treeNode(text).find('[aria-label^="Content of"]').click();
    /** The actions of a node show on hover */
    const nodeAction = (text, title) => treeNode(text).find(`button[title="${title}"]`).click({force: true});
    /** Asserts the text of the nodes under a parent, in their order (retried) */
    const expectChildren = (parentText, expected) =>
        treeNode(parentText)
            .parent()
            .find('[data-testid=entity-tree-node]')
            .should($nodes => {
                expect([...$nodes].slice(1).map(n => n.innerText.trim())).to.deep.eq(expected);
            });
    /** The search field of the open combobox (the closed ones keep theirs in the DOM) */
    const comboInput = () => cy.get('[cmdk-input]').filter(':visible').last();

    it('moves a branch under another parent, after showing what it affects', () => {
        visitTree();
        expand('Europe');
        nodeAction('France', 'Move…');

        cy.getBySel('form-dialog').within(() => {
            cy.contains('Move "France"').should('be.visible');
            // France and Paris, and the City value of the asset
            cy.contains('2 entities move (the branch included).').should('be.visible');
            cy.contains('1 attribute value references them').should('be.visible');
            // No parent picked yet: to the top level
            cy.contains('No parent: the entity and its branch move to the top level.').should('be.visible');
            cy.fieldByLabel('New parent').click();
        });
        comboInput().type('Asia');
        cy.contains('[cmdk-item]', 'Asia').click();
        cy.getBySel('form-dialog').contains('button', 'Move').should('not.be.disabled').click();
        cy.getBySel('form-dialog').should('not.exist');

        treeNode('France').should('not.exist');
        expand('Asia');
        treeNode('France').should('be.visible');

        childrenOf('asia').then(children => {
            expect(children.map(e => e.value)).to.include('France');
        });
        childrenOf('france').then(children => {
            // The branch moved along
            expect(children.map(e => e.value)).to.deep.eq(['Paris']);
            expect(children[0].hierarchyDepth).to.eq(2);
        });
    });

    it('reorders the children of a node with the arrows', () => {
        visitTree();
        expand('Americas');
        treeNode('Brazil').should('be.visible');
        expectChildren('Americas', ['Canada', 'Brazil']);

        nodeAction('Canada', 'Move down');
        expectChildren('Americas', ['Brazil', 'Canada']);

        // Saved
        visitTree();
        expand('Americas');
        treeNode('Canada').should('be.visible');
        expectChildren('Americas', ['Brazil', 'Canada']);

        nodeAction('Canada', 'Move up');
        expectChildren('Americas', ['Canada', 'Brazil']);
    });

    it('adds an empty level under a node', () => {
        visitTree();
        nodeAction('Asia', 'Add a child');
        cy.getBySel('entity-form-dialog').within(() => {
            cy.getBySel('entity-form-parent').should('contain', 'Asia');
            cy.getBySel('entity-form-placeholder').click();
            // An empty level has no value of its own
            cy.fieldByLabel('Value').should('be.disabled');
            cy.contains('button', 'Save').click();
        });
        expectToastText('Value saved');
        treeNode('Asia').parent().should('contain', 'empty level');

        childrenOf('asia').then(children => {
            const placeholders = children.filter(e => e.placeholder);
            expect(placeholders, 'one empty level under Asia').to.have.length(1);
            expect(placeholders[0].hierarchyDepth).to.eq(1);
        });
    });

    it('imports a tabulated hierarchy', () => {
        visitTree();
        cy.getBySel('entity-list-menu').click();
        cy.getBySel('entity-hierarchy-import').click();

        cy.getBySel('form-dialog').within(() => {
            cy.contains('Import the hierarchy of "Places"').should('be.visible');
            cy.get('[role=radio][aria-label="Tabulated text"]').click();
            cy.contains('button', 'Continue').click();
        });
        // The dialog of the format may still be closing
        cy.contains('[data-testid=form-dialog]', 'Import a tabulated hierarchy into "Places"').within(() => {
            cy.get('input[type=file]').selectFile(
                {contents: Cypress.Buffer.from('Oceania\n\tAustralia\n\t\tSydney\n\tFiji\n'), fileName: 'places.txt'},
                {force: true}
            );
            cy.getBySel('tabulated-data').should('contain.value', 'Sydney');
            cy.contains('button', 'Import').click();
        });
        expectToastText('Values imported');

        cy.getBySel('entity-tree', {timeout: 30000}).should('contain', 'Oceania');
        expand('Oceania');
        expectChildren('Oceania', ['Australia', 'Fiji']);
        expand('Australia');
        treeNode('Sydney').should('be.visible');

        entitiesAtDepth(2, 'Sydney').then(entities => {
            expect(entities, 'Sydney imported once, at the level 2').to.have.length(1);
        });
    });

    it('binds an attribute definition to levels of the hierarchy', () => {
        cy.visit(`${databoxUrl}/workspaces/${ctx.workspace.id}/manage/attributes`);
        routeDialog().within(() => {
            cy.getBySel('definition-create').click();
            cy.fieldByLabel('Name').type('Country');
            cy.fieldByLabel('Type').selectOption('Entity');
            cy.fieldByLabel('Policy').selectOption('Public');
            cy.fieldByLabel('Entity list').click();
        });
        // The popover of the list field (the metadata fields of the form have their own search)
        cy.get('[data-radix-popper-content-wrapper] [cmdk-input]').type('Places', {force: true});
        cy.get('[data-radix-popper-content-wrapper]').contains('[cmdk-item]', 'Places').click({force: true});

        routeDialog().within(() => {
            cy.fieldByLabel('Minimum hierarchy level').type('2');
            cy.fieldByLabel('Maximum hierarchy level').type('1');
            cy.contains('The minimum level must not exceed the maximum one').should('be.visible');

            cy.fieldByLabel('Minimum hierarchy level').clear().type('1');
            cy.contains('The minimum level must not exceed the maximum one').should('not.exist');
            // A few entities of the level as help
            cy.contains('e.g.').should('be.visible');
            cy.contains('button', 'Save').click();
        });
        expectToastText('Attribute saved');

        apiRequest({path: '/attribute-definitions', qs: {workspaceId: ctx.workspace.id, limit: 100}}).then(body => {
            const country = (body.member ?? []).find(d => d.name === 'Country');
            expect(country, 'Country saved').to.exist;
            expect(country.entityHierarchyDepthMin).to.eq(1);
            expect(country.entityHierarchyDepthMax).to.eq(1);
        });
    });

    it('flattens the list after a confirmation', () => {
        cy.visit(`${databoxUrl}/workspaces/${ctx.workspace.id}/manage/entities`);
        routeDialog().within(() => {
            cy.getBySel('definition-item').contains('Places').click();
            cy.fieldByLabel('Hierarchy (tree of values)').should('have.attr', 'aria-checked', 'true').click();
            cy.contains('button', 'Save').click();
        });
        cy.contains('The hierarchy will be deleted').should('be.visible');
        cy.contains('button', 'Delete the hierarchy').click();
        expectToastText('List saved');

        apiRequest({path: `/entity-lists/${ctx.list.id}`}).then(list => {
            expect(list.isHierarchy).to.eq(false);
        });
        // Back to the top level, once a worker flattened the list
        cy.waitUntil(() => entitiesAtDepth(0, 'Paris').then(entities => entities.length === 1), {
            timeout: 60000,
            interval: 250,
            message: 'Paris at the top level',
        });
        apiRequest({path: '/attribute-definitions', qs: {workspaceId: ctx.workspace.id, limit: 100}}).then(body => {
            const country = (body.member ?? []).find(d => d.name === 'Country');
            expect(country.entityHierarchyDepthMin ?? null).to.eq(null);
            expect(country.entityHierarchyDepthMax ?? null).to.eq(null);
        });
    });
});
