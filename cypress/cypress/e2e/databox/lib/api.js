/**
 * Databox API helpers used to seed and clean test data. Requests are made
 * with the `databox-admin` service account (client credentials), which has
 * the `databox-admin` role.
 */
import {
    databoxAdminClientId,
    databoxAdminClientSecret,
    databoxApiUrl,
    databoxClientId,
    databoxUrl,
    keycloakRealm,
    keycloakUrl,
} from '../../lib/urls';
import {visitStoragePage} from '../../lib/session';

const tokenUrl = `${keycloakUrl}/realms/${keycloakRealm}/protocol/openid-connect/token`;

let cachedToken;

export function getAdminToken() {
    if (cachedToken && cachedToken.expiresAt > Date.now() + 30000) {
        return cy.wrap(cachedToken.value, {log: false});
    }

    return cy
        .request({
            method: 'POST',
            url: tokenUrl,
            form: true,
            body: {
                grant_type: 'client_credentials',
                client_id: databoxAdminClientId,
                client_secret: databoxAdminClientSecret,
            },
        })
        .then(res => {
            expect(res.body).to.have.property('access_token');
            cachedToken = {
                value: res.body.access_token,
                expiresAt: Date.now() + res.body.expires_in * 1000,
            };

            return cachedToken.value;
        });
}

let cachedUserToken;

/**
 * Token used to seed data: the logged-in user's token (entities get a real
 * owner, unlike the service account which requires an explicit `ownerId`).
 * Requires a `login()` beforehand; a page of the app's origin is loaded if
 * needed so that the cached session storage is available.
 */
export function getSeedToken() {
    if (cachedUserToken && cachedUserToken.expiresAt > Date.now() + 30000) {
        return cy.wrap(cachedUserToken.value, {log: false});
    }

    return cy
        .window({log: false})
        .then(win => {
            if (!String(win.location.href).startsWith(databoxUrl)) {
                visitStoragePage(databoxUrl);
            }
        })
        .then(() => getUserToken(databoxClientId))
        .then(token => {
            cachedUserToken = {value: token, expiresAt: Date.now() + 4 * 60 * 1000};

            return token;
        });
}

/**
 * Access token of the user currently logged in the app (refresh-token grant
 * with the public client), read from the app's localStorage.
 */
export function getUserToken(clientId) {
    return cy.window({log: false}).then(win => {
        const raw = win.localStorage.getItem('dbx.auth');
        expect(raw, 'stored refresh token').to.be.a('string');
        const {refreshToken} = JSON.parse(raw);

        return cy
            .request({
                method: 'POST',
                url: tokenUrl,
                form: true,
                body: {
                    grant_type: 'refresh_token',
                    client_id: clientId,
                    refresh_token: refreshToken,
                },
            })
            .then(res => {
                if (res.body.refresh_token) {
                    win.localStorage.setItem(
                        'dbx.auth',
                        JSON.stringify({
                            refreshToken: res.body.refresh_token,
                            refreshExpiresAt: res.body.refresh_expires_in
                                ? Math.floor(Date.now() / 1000) + res.body.refresh_expires_in
                                : undefined,
                        })
                    );
                }

                return res.body.access_token;
            });
    });
}

export function apiRequest({method = 'GET', path, body, token, qs, failOnStatusCode = true, headers = {}}) {
    const doRequest = t =>
        cy
            .request({
                method,
                url: `${databoxApiUrl}${path}`,
                body,
                qs,
                failOnStatusCode,
                headers: {
                    Accept: 'application/ld+json',
                    'Content-Type': method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json',
                    // Keep the stack quiet: no webhook / notification for seeded data
                    'X-Webhook-Disabled': 'true',
                    'X-Notification-Disabled': 'true',
                    ...headers,
                },
                auth: {bearer: t},
            })
            .then(res => res.body);

    return token ? doRequest(token) : getSeedToken().then(doRequest);
}

export const iri = (entity, id) => `/${entity}/${id}`;

/**
 * Distinct single-word names: the asset name is indexed for prefix matching,
 * so a query must start with the beginning of the name.
 */
export const ASSET_NAMES = ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot'];

/**
 * A user other than the logged-in admin, needed by the permission, filter rule
 * and asset policy pickers. The databox fixtures create it the same way, so a
 * stack loaded with them already has it — creating it again is a 409.
 */
export function ensureUser(username) {
    return getAdminToken().then(token =>
        cy.request({
            method: 'POST',
            url: `${keycloakUrl}/admin/realms/${keycloakRealm}/users`,
            auth: {bearer: token},
            failOnStatusCode: false,
            body: {
                username,
                email: `${username}@phrasea.local`,
                emailVerified: true,
                enabled: true,
                credentials: [
                    {type: 'password', value: 'xxx', temporary: true},
                ],
            },
        }).then(res => {
            expect(res.status, `create user ${username}`).to.be.oneOf([201, 409]);
        })
    );
}

/**
 * Keycloak id of a user, which is also its Databox user id (`ownerId`...).
 */
export function getUserId(username) {
    return getAdminToken().then(token =>
        cy
            .request({
                method: 'GET',
                url: `${keycloakUrl}/admin/realms/${keycloakRealm}/users`,
                qs: {username, exact: true},
                auth: {bearer: token},
            })
            .then(res => {
                expect(res.body, `user ${username}`).to.have.length(1);

                return res.body[0].id;
            })
    );
}

export function uniqueName(prefix) {
    return `${prefix} ${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;
}

export function createWorkspace(data = {}) {
    const name = data.name ?? uniqueName('E2E');

    return apiRequest({
        method: 'POST',
        path: '/workspaces',
        body: {
            name,
            slug: name.toLowerCase().replace(/[^a-z0-9]+/g, '-'),
            enabledLocales: ['en', 'fr'],
            ...data,
        },
    });
}

export function deleteWorkspace(id) {
    return apiRequest({method: 'DELETE', path: `/workspaces/${id}`, failOnStatusCode: false});
}

export function createCollection(workspaceId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/collections',
        body: {workspace: iri('workspaces', workspaceId), ...data},
    });
}

export function createEntityList(workspaceId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/entity-lists',
        body: {workspace: iri('workspaces', workspaceId), ...data},
    });
}

/**
 * Replicates the defaults the admin UI gives a new workspace
 * (`WorkspaceCreator`): a public rendition policy, the Main / Preview /
 * Thumbnail rendition chain and the metadata + rendition integrations,
 * without which uploads never get a thumbnail.
 */
export function seedWorkspaceDefaults(workspaceId) {
    const ctx = {};
    const ws = iri('workspaces', workspaceId);

    return apiRequest({
        method: 'POST',
        path: '/rendition-policies',
        body: {workspace: ws, name: 'Public', public: true, editable: true},
    })
        .then(policy => {
            ctx.renditionPolicy = policy;

            return apiRequest({
                method: 'POST',
                path: '/rendition-definitions',
                body: {workspace: ws, policy: iri('rendition-policies', policy.id), name: 'Main', key: 'main', buildMode: 1, useAsSource: true, useAsMain: true, substitutable: true, download: true},
            });
        })
        .then(main => {
            ctx.main = main;

            return cy.fixture('renditions/preview.yaml').then(definition =>
                apiRequest({
                    method: 'POST',
                    path: '/rendition-definitions',
                    body: {workspace: ws, policy: iri('rendition-policies', ctx.renditionPolicy.id), parent: iri('rendition-definitions', main.id), name: 'Preview', key: 'preview', buildMode: 2, definition, useAsPreview: true, substitutable: true, download: true},
                })
            );
        })
        .then(preview => {
            ctx.preview = preview;

            return cy.fixture('renditions/thumbnail.yaml').then(definition =>
                apiRequest({
                    method: 'POST',
                    path: '/rendition-definitions',
                    body: {workspace: ws, policy: iri('rendition-policies', ctx.renditionPolicy.id), parent: iri('rendition-definitions', preview.id), name: 'Thumbnail', key: 'thumbnail', buildMode: 2, definition, useAsThumbnail: true, substitutable: true, download: true},
                })
            );
        })
        .then(thumbnail => {
            ctx.thumbnail = thumbnail;

            return apiRequest({
                method: 'POST',
                path: '/integrations',
                body: {workspace: ws, integration: 'core.read_metadata', public: false, enabled: true},
            });
        })
        .then(() =>
            apiRequest({
                method: 'POST',
                path: '/integrations',
                body: {workspace: ws, integration: 'core.rendition', public: true, enabled: true},
            })
        )
        .then(() => ctx);
}

export function createAttributePolicy(workspaceId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/attribute-policies',
        body: {
            workspace: iri('workspaces', workspaceId),
            name: 'Public',
            public: true,
            editable: true,
            ...data,
        },
    });
}

export function createAttributeDefinition(workspaceId, policyId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/attribute-definitions',
        body: {
            workspace: iri('workspaces', workspaceId),
            policy: iri('attribute-policies', policyId),
            type: 'text',
            searchable: true,
            editable: true,
            editableInGui: true,
            enabled: true,
            ...data,
        },
    });
}

/**
 * A value of an entity list, e.g. a pending proposal (`status: 1`).
 */
export function createAttributeEntity(listId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/attribute-entities',
        body: {list: iri('entity-lists', listId), ...data},
    });
}

/**
 * Creates an asset without a file (fast, no worker involved).
 */
export function createAsset(workspaceId, data = {}) {
    return apiRequest({
        method: 'POST',
        path: '/assets',
        body: {workspace: iri('workspaces', workspaceId), ...data},
    });
}

export function getAsset(id) {
    return apiRequest({path: `/assets/${id}`});
}

/**
 * Uploads a fixture through the multipart flow (POST /uploads, PUT to the
 * presigned URL, POST /assets with `multipart`), exactly as the client does.
 */
export function uploadAssetFromFixture(workspaceId, fixture, data = {}, mime = 'image/png') {
    return cy.fixture(fixture, 'binary').then(binary => {
        const blob = Cypress.Blob.binaryStringToBlob(binary, mime);
        const filename = fixture.split('/').pop();

        return getSeedToken().then(token =>
            apiRequest({
                method: 'POST',
                path: '/uploads',
                token,
                body: {filename, type: mime, size: blob.size},
            }).then(init =>
                // The presigned URLs of the first parts come with the upload, keyed by part number
                cy
                    .request({method: 'PUT', url: init.urls[1], body: blob, headers: {'Content-Type': mime}})
                    .then(res => {
                        const etag = res.headers.etag;
                        expect(etag, 'ETag from storage').to.be.a('string');

                        return apiRequest({
                            method: 'POST',
                            path: '/assets',
                            token,
                            body: {
                                workspace: iri('workspaces', workspaceId),
                                name: filename,
                                ...data,
                                multipart: {
                                    uploadId: init.id,
                                    parts: [{ETag: etag, PartNumber: 1}],
                                },
                            },
                        });
                    })
            )
        );
    });
}

/**
 * Search assets (ES) — used to wait for indexation.
 */
export function searchAssets(qs) {
    return apiRequest({path: '/assets', qs});
}

export function waitForIndexed(qs, expectedCount, options = {}) {
    return cy.waitUntil(
        () => searchAssets(qs).then(body => body.totalItems >= expectedCount),
        {timeout: 90000, interval: 250, message: `${expectedCount} indexed asset(s) for ${JSON.stringify(qs)}`, ...options}
    );
}

/**
 * Waits for one asset to be listed by the search index. A text query alone is
 * not enough: names are tokenized, so `e2e-no-file` matches every `e2e-*`
 * asset already indexed.
 */
export function waitForAssetIndexed(id, qs = {}) {
    return cy.waitUntil(
        () => searchAssets(qs).then(body => (body.member ?? []).some(a => a.id === id)),
        {timeout: 90000, interval: 250, message: `asset ${id} indexed`}
    );
}

/**
 * Baskets are listed from the search index, which is fed asynchronously: a
 * freshly created basket shows up in the panel only once the API lists it.
 */
export function waitForBasketListed(name) {
    return cy.waitUntil(
        () =>
            apiRequest({path: '/baskets'}).then(body =>
                (body.member ?? []).some(b => b.name === name)
            ),
        {timeout: 60000, message: `basket "${name}" indexed`}
    );
}

export function waitForAsset(id, predicate, message = 'asset state') {
    return cy.waitUntil(() => getAsset(id).then(predicate), {timeout: 120000, message});
}

/**
 * Seeds a complete workspace: attribute policy + a "Description" text
 * attribute + a "Keywords" multi-valued facetable attribute + a "Tags"
 * multi-valued entity attribute (its "Tags" list holding the colored values
 * "online" and "offline"), a collection tree and a few assets. Returns a plain
 * object usable across tests of a spec.
 *
 * A spec only asks for what it uses:
 * - `renditions: false`: none of the rendition policy, definitions and
 *   integrations of `seedWorkspaceDefaults()`, which only files need;
 * - `tags: false`: no "Tags" list nor attribute;
 * - `waitIndexed: false`: the seeded assets are not waited for in the search
 *   index, for a spec waiting for more assets afterwards.
 */
export function seedWorkspace({assets = 3, name, renditions = true, tags = true, waitIndexed = true} = {}) {
    const ctx = {};

    return createWorkspace(name ? {name} : {})
        .then(ws => {
            ctx.workspace = ws;

            if (renditions) {
                return seedWorkspaceDefaults(ws.id).then(defaults => {
                    ctx.renditions = defaults;
                });
            }
        })
        .then(() => createAttributePolicy(ctx.workspace.id))
        .then(policy => {
            ctx.policy = policy;

            // The asset "name" is stored in the attribute flagged `fillFromName`
            return createAttributeDefinition(ctx.workspace.id, policy.id, {
                name: 'Title',
                fillFromName: true,
                namePriority: 1,
                sortable: true,
                // Assets and stories (AssetTypeEnum::Both), like WorkspaceCreator
                target: 3,
            });
        })
        .then(def => {
            ctx.title = def;

            return createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {name: 'Description', sortable: true});
        })
        .then(def => {
            ctx.description = def;

            return createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {
                name: 'Keywords',
                multiple: true,
                facetEnabled: true,
                sortable: true,
                suggest: true,
            });
        })
        .then(def => {
            ctx.keywords = def;

            if (tags) {
                return seedTags(ctx);
            }
        })
        .then(() => createCollection(ctx.workspace.id, {name: 'Sport'}))
        .then(c => {
            ctx.sport = c;

            return createCollection(ctx.workspace.id, {name: 'Football', parent: iri('collections', c.id)});
        })
        .then(c => {
            ctx.football = c;

            return createCollection(ctx.workspace.id, {name: 'Entertainment'});
        })
        .then(c => {
            ctx.entertainment = c;
            ctx.assets = [];
            const chain = [];
            for (let i = 1; i <= assets; i++) {
                const attributes = [
                    {definitionId: ctx.description.id, value: `${ASSET_NAMES[i - 1]} description`},
                    {definitionId: ctx.keywords.id, value: i % 2 === 0 ? 'even' : 'odd'},
                ];
                if (tags) {
                    attributes.push({definitionId: ctx.tags.id, value: i % 2 === 0 ? ctx.tagOnline.id : ctx.tagOffline.id});
                }
                chain.push(() =>
                    createAsset(ctx.workspace.id, {
                        name: ASSET_NAMES[i - 1],
                        collection: iri('collections', i % 2 === 0 ? ctx.football.id : ctx.sport.id),
                        attributes,
                    }).then(a => {
                        ctx.assets.push(a);
                    })
                );
            }

            return chain.reduce((prev, fn) => prev.then(fn), cy.wrap(null, {log: false}));
        })
        .then(() => {
            if (waitIndexed) {
                waitForIndexed({'workspaces[]': ctx.workspace.id}, assets);
            }
        })
        .then(() => ctx);
}

/** The "Tags" entity list of `seedWorkspace()`, its values and its attribute */
function seedTags(ctx) {
    return createEntityList(ctx.workspace.id, {name: 'Tags', withColors: true})
        .then(list => {
            ctx.tagList = list;

            return createAttributeEntity(list.id, {value: 'online', color: '#7EF284'});
        })
        .then(entity => {
            ctx.tagOnline = entity;

            return createAttributeEntity(ctx.tagList.id, {value: 'offline', color: '#FF0000'});
        })
        .then(entity => {
            ctx.tagOffline = entity;

            return createAttributeDefinition(ctx.workspace.id, ctx.policy.id, {
                name: 'Tags',
                type: 'entity',
                entityList: iri('entity-lists', ctx.tagList.id),
                multiple: true,
                facetEnabled: true,
            });
        })
        .then(def => {
            ctx.tags = def;
        });
}
