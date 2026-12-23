<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Writes, next to a dump, the shell script that creates its users and groups in another Keycloak.
 *
 * The dump refers to the users and groups by their Keycloak identifiers. The admin API creates an
 * account with an identifier of its own, except for the partial import of a realm, which keeps
 * the identifiers it is given: the script sends one, then checks that every identifier exists.
 */
final readonly class KeycloakScript
{
    public const string FILE = 'keycloak.sh';

    /**
     * Stands for the credentials of each user in the body: the script replaces it when it is given a password.
     */
    private const string NO_CREDENTIALS = '"credentials":[]';

    public static function write(DatasetConfig $config, string $directory): void
    {
        $path = $directory.'/'.self::FILE;
        file_put_contents($path, self::render($config));
        chmod($path, 0o755);
    }

    public static function render(DatasetConfig $config): string
    {
        $prefix = KeycloakProvisioner::prefixOf($config->users);
        $groupCount = count($config->groups);

        $groups = [];
        $ids = [];
        foreach ($config->groups as $group) {
            $groups[] = self::json(['id' => $group['id'], 'name' => $group['name'], 'path' => '/'.$group['name']]);
            $ids[] = sprintf('groups %s %s', $group['id'], $group['name']);
        }
        $users = [];
        foreach ($config->users as $index => $user) {
            $users[] = self::json([
                'id' => $user['id'],
                ...KeycloakProvisioner::userRepresentation($user['username'], $prefix),
                'groups' => array_map(static fn (int $groupIndex): string => '/'.$config->groups[$groupIndex]['name'], DatasetConfig::groupIndexesOfUser($index, $groupCount)),
                'credentials' => [],
            ]);
            $ids[] = sprintf('users %s %s', $user['id'], $user['username']);
        }

        $data = sprintf("\"groups\":[\n%s\n],\n\"users\":[\n%s\n]}", implode(",\n", $groups), implode(",\n", $users));

        return strtr(self::TEMPLATE, [
            '__USERS__' => (string) count($config->users),
            '__GROUPS__' => (string) $groupCount,
            '__ASSETS__' => (string) $config->assets,
            '__SEED__' => (string) $config->seed,
            '__NO_CREDENTIALS__' => self::NO_CREDENTIALS,
            '__DATA__' => $data,
            '__IDS__' => implode("\n", $ids),
        ]);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private const string TEMPLATE = <<<'SH'
        #!/bin/sh
        # Creates the __USERS__ users and __GROUPS__ groups of this performance dataset (__ASSETS__ assets, seed __SEED__)
        # in a Keycloak realm, with the identifiers its dump refers to. Run it before loading the dump
        # on a stack whose Keycloak does not hold them. Written by app:perf-dataset:generate.
        #
        #   KEYCLOAK_URL=https://keycloak.example.com KEYCLOAK_ADMIN=admin KEYCLOAK_ADMIN_PASSWORD=… sh keycloak.sh
        #
        # KEYCLOAK_URL          base URL of Keycloak (required)
        # KEYCLOAK_REALM        realm of the application (default: phrasea)
        # Credentials, the first ones set:
        #   KEYCLOAK_TOKEN                             an access token
        #   KEYCLOAK_CLIENT_ID, KEYCLOAK_CLIENT_SECRET a client of the realm whose service account holds the
        #                                              "manage-realm" and "manage-users" roles of "realm-management"
        #   KEYCLOAK_ADMIN, KEYCLOAK_ADMIN_PASSWORD    an administrator of the master realm
        # PERF_USER_PASSWORD    password of the users created (default: none, they cannot log in)
        # IF_EXISTS             SKIP (default): an account of the same name is kept as it is;
        #                       OVERWRITE: it is deleted, then created with the identifier of the dump
        # CURL_OPTIONS          extra options of curl, e.g. --insecure
        #
        # Needs curl and awk. Running it again changes nothing, unless IF_EXISTS=OVERWRITE: the accounts are then
        # created again.

        set -eu

        : "${KEYCLOAK_URL:?is required, e.g. https://keycloak.example.com}"
        url=${KEYCLOAK_URL%/}
        realm=${KEYCLOAK_REALM:-phrasea}
        if_exists=${IF_EXISTS:-SKIP}
        case $if_exists in
            SKIP | OVERWRITE) ;;
            *) echo "IF_EXISTS must be SKIP or OVERWRITE" >&2; exit 1 ;;
        esac

        body_file=$(mktemp)
        trap 'rm -f "$body_file"' EXIT

        fail() {
            echo "$1" >&2
            cat "$body_file" >&2
            echo >&2
            exit 1
        }

        # Prints the HTTP status of the request; its body goes to $body_file
        request() {
            # shellcheck disable=SC2086
            curl -sS ${CURL_OPTIONS:-} -o "$body_file" -w '%{http_code}' "$@"
        }

        fetch_token() {
            if [ -n "${KEYCLOAK_TOKEN:-}" ]; then
                token=$KEYCLOAK_TOKEN
                return
            fi
            if [ -n "${KEYCLOAK_CLIENT_ID:-}" ]; then
                status=$(request -d grant_type=client_credentials \
                    --data-urlencode "client_id=$KEYCLOAK_CLIENT_ID" \
                    --data-urlencode "client_secret=${KEYCLOAK_CLIENT_SECRET:?is required with KEYCLOAK_CLIENT_ID}" \
                    "$url/realms/$realm/protocol/openid-connect/token")
            elif [ -n "${KEYCLOAK_ADMIN:-}" ]; then
                status=$(request -d grant_type=password -d client_id=admin-cli \
                    --data-urlencode "username=$KEYCLOAK_ADMIN" \
                    --data-urlencode "password=${KEYCLOAK_ADMIN_PASSWORD:?is required with KEYCLOAK_ADMIN}" \
                    "$url/realms/master/protocol/openid-connect/token")
            else
                echo "Set KEYCLOAK_TOKEN, KEYCLOAK_CLIENT_ID and KEYCLOAK_CLIENT_SECRET, or KEYCLOAK_ADMIN and KEYCLOAK_ADMIN_PASSWORD" >&2
                exit 1
            fi
            [ "$status" = 200 ] || fail "Cannot get an access token (HTTP $status):"
            token=$(sed -n 's/.*"access_token" *: *"\([^"]*\)".*/\1/p' "$body_file")
            [ -n "$token" ] || fail "No access token in the answer:"
        }

        # The groups are created before the users that are members of them
        data() {
            printf '{"ifResourceExists":"%s",\n' "$if_exists"
            cat <<'JSON'
        __DATA__
        JSON
        }

        # Puts the password, escaped for JSON, in place of the empty credentials of every user
        with_password() {
            if [ -z "${PERF_USER_PASSWORD:-}" ]; then
                cat
                return
            fi
            awk -v placeholder='__NO_CREDENTIALS__' '
                function escape(s,    out, i, c) {
                    out = ""
                    for (i = 1; i <= length(s); i++) {
                        c = substr(s, i, 1)
                        if (c in control) out = out control[c]
                        else if (c == "\\" || c == "\"") out = out "\\" c
                        else out = out c
                    }
                    return out
                }
                BEGIN {
                    # JSON forbids the control characters in a string
                    for (i = 1; i < 32; i++) control[sprintf("%c", i)] = sprintf("\\u%04x", i)
                    credentials = "\"credentials\":[{\"type\":\"password\",\"value\":\"" escape(ENVIRON["PERF_USER_PASSWORD"]) "\",\"temporary\":false}]"
                }
                {
                    line = $0
                    out = ""
                    while ((i = index(line, placeholder)) > 0) {
                        out = out substr(line, 1, i - 1) credentials
                        line = substr(line, i + length(placeholder))
                    }
                    print out line
                }'
        }

        fetch_token

        status=$(data | with_password | request -X POST \
            -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
            --data-binary @- "$url/admin/realms/$realm/partialImport")
        [ "$status" = 200 ] || fail "The import of the users and groups failed (HTTP $status):"
        count() {
            sed -n "s/.*\"$1\" *: *\([0-9]*\).*/\1/p" "$body_file"
        }
        echo "Users and groups: $(count added) added, $(count overwritten) overwritten, $(count skipped) already there"

        # A skipped account may be one of the same name with another identifier: the dump would not refer to it
        missing=0
        while read -r kind id name; do
            status=$(request -H "Authorization: Bearer $token" "$url/admin/realms/$realm/$kind/$id")
            if [ "$status" = 401 ]; then
                fetch_token
                status=$(request -H "Authorization: Bearer $token" "$url/admin/realms/$realm/$kind/$id")
            fi
            case $status in
                200) ;;
                404)
                    echo "\"$name\" exists with another identifier than $id" >&2
                    missing=$((missing + 1))
                    ;;
                *) fail "Cannot check \"$name\" (HTTP $status):" ;;
            esac
        done <<'IDS'
        __IDS__
        IDS

        if [ "$missing" -gt 0 ]; then
            echo "$missing account(s) of the dump are missing: run again with IF_EXISTS=OVERWRITE to replace the accounts of the same name." >&2
            exit 1
        fi
        echo "Every user and group of the dump is in the realm \"$realm\"."

        SH;
}
