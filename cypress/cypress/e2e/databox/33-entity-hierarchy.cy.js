/**
 * Feature 33 — Entity hierarchies: the tree of a hierarchical list, and the
 * attributes bound to levels of it, picked level by level in the asset editor.
 */
import {apiRequest, createAttributeDefinition, createAttributeEntity, createEntityList, deleteWorkspace, iri, seedWorkspace} from './lib/api';
import {expectToastText, login, routeDialog, visitAssetView, visitWorkspace} from './lib/app';
import {databoxUrl} from '../lib/urls';

describe('Entity hierarchies', () => {
    let ctx;
    // A unique name: the search finds the fields of every workspace by their slug, made of the name
    const suffix = Date.now().toString(36);
    const countrySlug = `country${suffix}`;

    /**
     * Geography: Europe (0) ─ France (1) ─ Paris (2)
     *            Asia (0)   ─ Japan (1)
     * Country accepts the level 1, City the level 2 (typed values allowed).
     */
    before(() => {
        login();
        seedWorkspace({assets: 1, renditions: false, tags: false})
            .then(c => {
                ctx = c;
                ctx.e = {};

                return createEntityList(ctx.workspace.id, {name: 'Geography', allowNewValues: true});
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
                    .then(() => node('japan', 'Japan', 'asia'));
            })
            .then(() =>
                createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {
                    name: `Country ${suffix}`,
                    type: 'entity',
                    entityList: iri('entity-lists', ctx.list.id),
                    entityHierarchyDepthMin: 1,
                    entityHierarchyDepthMax: 1,
                })
            )
            .then(def => {
                ctx.country = def;

                return createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {
                    name: 'City',
                    type: 'entity',
                    entityList: iri('entity-lists', ctx.list.id),
                    entityHierarchyDepthMin: 2,
                    entityHierarchyDepthMax: 2,
                });
            })
            .then(def => {
                ctx.city = def;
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
    });

    const childrenOf = parentKey =>
        apiRequest({path: '/attribute-entities', qs: {parent: ctx.e[parentKey].id, limit: 50}}).then(body => body.member ?? []);

    /** The picker of an entity field of the asset editor, opened */
    const openPicker = definition => {
        cy.get(`#attr-${definition.id}`, {timeout: 30000}).should('be.visible').click();
        cy.get('[cmdk-input]').should('be.visible');
    };
    const pickerItem = text => cy.contains('[cmdk-item]', text);
    const openLevel = text => cy.get(`[aria-label="Show the values under ${text}"]`).click();

    it('browses the tree of the list and adds a child', () => {
        cy.visit(`${databoxUrl}/workspaces/${ctx.workspace.id}/manage/entities/${ctx.list.id}/manage`);
        routeDialog();
        const treeNode = text => cy.getBySel('entity-tree').contains('[data-testid=entity-tree-node]', text);

        cy.getBySel('entity-tree', {timeout: 30000}).within(() => {
            cy.contains('Europe').should('be.visible');
            cy.contains('Asia').should('be.visible');
            cy.contains('France').should('not.exist');
        });

        treeNode('Europe').find('[aria-label^="Content of"]').click();
        treeNode('France').should('be.visible').click();
        cy.getBySel('entity-table-parent').should('contain', 'Children of "Europe / France"');
        cy.getBySel('entity-grid').contains('[data-testid=cell-value]', 'Paris').should('be.visible');

        // The actions of a node show on hover
        treeNode('France').find('[data-testid=entity-tree-add-child]').click({force: true});
        cy.getBySel('entity-form-dialog').within(() => {
            cy.getBySel('entity-form-parent').should('contain', 'Europe / France');
            cy.fieldByLabel('Value').type('Lyon');
            cy.contains('button', 'Save').click();
        });
        expectToastText('Value saved');
        cy.getBySel('entity-grid').contains('[data-testid=cell-value]', 'Lyon').should('be.visible');

        childrenOf('france').then(children => {
            const lyon = children.find(e => e.value === 'Lyon');
            expect(lyon, 'Lyon under France').to.exist;
            expect(lyon.hierarchyDepth).to.eq(2);
        });
    });

    it('picks a value level by level in the asset editor', () => {
        visitAssetView(ctx.assets[0].id, 'edit');
        openPicker(ctx.country);

        // The top level is out of the bounds of Country: greyed, a click selects nothing
        pickerItem('Asia').should('be.visible');
        pickerItem('Europe').find('.opacity-50').should('exist');
        pickerItem('Europe').click();
        cy.get('[cmdk-input]').should('be.visible');
        cy.get(`#attr-${ctx.country.id}`).should('not.contain', 'Europe');

        // Only the arrow goes down
        openLevel('Europe');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe');
        pickerItem('France').find('.opacity-50').should('not.exist');
        pickerItem('France').click();
        cy.get('[cmdk-input]').should('not.exist');
        cy.get(`#attr-${ctx.country.id}`).should('contain', 'France');

        cy.getBySel('asset-view').contains('button', 'Save').click();
        expectToastText('Asset saved');

        visitAssetView(ctx.assets[0].id, 'edit');
        cy.get(`#attr-${ctx.country.id}`, {timeout: 30000}).should('contain', 'France');
    });

    it('browses the levels of the picker with the arrow keys', () => {
        visitAssetView(ctx.assets[0].id, 'edit');
        openPicker(ctx.city);
        const input = () => cy.get('[cmdk-input]');

        // Down highlights the next value, right opens its level
        pickerItem('Asia').should('have.attr', 'data-selected', 'true');
        input().type('{downArrow}');
        pickerItem('Europe').should('have.attr', 'data-selected', 'true');
        input().type('{rightArrow}');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe');
        pickerItem('France').should('have.attr', 'data-selected', 'true');
        input().type('{rightArrow}');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe / France');
        pickerItem('Paris').should('be.visible');

        // Paris is at the deepest level of City: nothing to open
        input().type('{rightArrow}');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe / France');

        // Left and Backspace, nothing typed: the upper level
        input().type('{leftArrow}');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe');
        input().type('{backspace}');
        cy.getBySel('hierarchy-level').should('not.exist');
        pickerItem('Asia').should('be.visible');

        // Something typed: left and Backspace edit the text, the level stays
        openLevel('Europe');
        input().type('Fr{leftArrow}{leftArrow}');
        input().type('{selectAll}{backspace}');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe');
        input().type('{esc}');
    });

    it('browses the levels of a field in the completion of the search', () => {
        const suggestions = () => cy.getBySel('search-suggestion-value');
        const activeSuggestion = () => cy.get('[data-testid^=search-suggestion-][aria-selected=true]');
        /** Highlights a value of the top level with the down arrow, whatever their order */
        const highlightTop = text =>
            suggestions().then($items => {
                const index = [...$items].findIndex(el => el.innerText.includes(text));
                cy.getBySel('search-input').type('{downArrow}'.repeat(index + 1));
            });
        visitWorkspace(ctx.workspace.id);
        cy.getBySel('search-input').type(`${countrySlug}:`);

        // The top level, without the upper level entry
        suggestions().should('have.length', 2).and('contain', 'Europe').and('contain', 'Asia');
        cy.getBySel('search-suggestion-up').should('not.exist');

        // Right opens the level of the highlighted value
        highlightTop('Europe');
        activeSuggestion().should('contain', 'Europe');
        cy.getBySel('search-input').type('{rightArrow}');
        cy.getBySel('search-suggestion-up').should('contain', 'Europe');
        suggestions().should('have.length', 1).and('contain', 'France');

        // France is at the deepest level of Country: nothing to open
        cy.getBySel('search-input').type('{downArrow}{downArrow}');
        activeSuggestion().should('contain', 'France');
        cy.getBySel('search-input').type('{rightArrow}');
        cy.getBySel('search-suggestion-up').should('contain', 'Europe');
        suggestions().should('have.length', 1).and('contain', 'France');

        // Left, nothing typed after the field: the upper level
        cy.getBySel('search-input').type('{leftArrow}');
        cy.getBySel('search-suggestion-up').should('not.exist');
        suggestions().should('have.length', 2);

        // The other branch, then Enter on a value of the level filters on it
        highlightTop('Asia');
        activeSuggestion().should('contain', 'Asia');
        cy.getBySel('search-input').type('{rightArrow}');
        cy.getBySel('search-suggestion-up').should('contain', 'Asia');
        // The values of the level are loaded after it opens
        suggestions().should('have.length', 1).and('contain', 'Japan');
        cy.getBySel('search-input').type('{downArrow}{downArrow}');
        activeSuggestion().should('contain', 'Japan');
        cy.getBySel('search-input').type('{enter}');
        cy.getBySel('search-input').should('have.value', '');
        cy.location('search').should(qs => {
            expect(decodeURIComponent(qs)).to.contain(ctx.e.japan.id);
        });
    });

    it('adds a typed value under the level being browsed', () => {
        visitAssetView(ctx.assets[0].id, 'edit');
        openPicker(ctx.city);

        openLevel('Europe');
        openLevel('France');
        cy.getBySel('hierarchy-level').should('have.text', 'Europe / France');
        pickerItem('Paris').should('be.visible');

        cy.get('[cmdk-input]').type('Marseille');
        cy.getBySel('hierarchy-add-free-value').should('contain', 'Add "Marseille" under France').click();
        cy.get(`#attr-${ctx.city.id}`).should('contain', 'Marseille');

        cy.getBySel('asset-view').contains('button', 'Save').click();
        expectToastText('Asset saved');

        childrenOf('france').then(children => {
            const marseille = children.find(e => e.value === 'Marseille');
            expect(marseille, 'Marseille under France').to.exist;
            expect(marseille.hierarchyDepth).to.eq(2);
        });
    });
});
