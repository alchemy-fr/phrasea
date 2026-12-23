<?php

declare(strict_types=1);

namespace App\Configurator\Vendor\Keycloak;

interface KeycloakInterface
{
    final public const string ROLE_ADMIN = 'admin';
    final public const string ROLE_TECH = 'tech';
    final public const string ROLE_USER_ADMIN = 'user-admin';
    final public const string ROLE_GROUP_ADMIN = 'group-admin';

    /**
     * Built-in client scope of Keycloak (26.8.2 and later): its Admin REST API answers 401 to the access
     * tokens issued without it, whatever the roles of their owner.
     */
    final public const string ADMIN_API_SCOPE = 'kc-admin-api';
}
