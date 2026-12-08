import {keycloakRealm, keycloakUrl} from './urls';

const tokenUrl = `${keycloakUrl}/realms/${keycloakRealm}/protocol/openid-connect/token`;

/**
 * A page of an app's origin that loads none of the app (the static page of
 * the Keycloak silent sign-in): enough to reach the localStorage where the
 * app keeps its session, without the cost of a full page load.
 */
export function visitStoragePage(appUrl) {
    cy.visit(`${appUrl}/silent-check-sso.html`, {log: false});
}

/**
 * `validate` of a `cy.session` restored for an app: the refresh token the app
 * stored is not about to expire, and Keycloak still accepts it (a sign-out
 * ends the Keycloak session of every app). Any failure makes `cy.session`
 * sign in again.
 */
export function validateStoredSession(appUrl, storageKey, clientId) {
    visitStoragePage(appUrl);

    return cy.window({log: false}).then(win => {
        const raw = win.localStorage.getItem(storageKey);
        expect(raw, 'stored session').to.be.a('string');
        const {refreshToken, refreshExpiresAt} = JSON.parse(raw);
        if (refreshExpiresAt) {
            // The session must outlive the test that restores it
            expect(refreshExpiresAt, 'refresh token expiry').to.be.greaterThan(Date.now() / 1000 + 120);
        }

        return cy
            .request({
                method: 'POST',
                url: tokenUrl,
                form: true,
                failOnStatusCode: false,
                log: false,
                body: {
                    grant_type: 'refresh_token',
                    client_id: clientId,
                    refresh_token: refreshToken,
                },
            })
            .then(res => {
                expect(res.status, 'refresh token accepted').to.equal(200);
            });
    });
}
