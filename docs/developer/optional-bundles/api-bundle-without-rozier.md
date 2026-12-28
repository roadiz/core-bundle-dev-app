# Using Roadiz without the back-office

`roadiz/rozier-bundle` is the back-office of Roadiz 2.8, and its login page opens the sessions of `/rz-admin`. A project
administered through the [admin API](./api-bundle.md) only may leave it out. `RoadizApiBundle` then adds its own login
page, for the pages it serves to back-office users:

- the [personal token pages](./api-bundle.md#listing-and-revoking-your-tokens) (`/rz-admin/api/tokens`,
  `/rz-admin/cli/tokens`);
- the consent page of the [browser login](./api-bundle.md#browser-login) (`/rz-admin/cli/authorize`);
- the documentation of the admin API (`/rz-admin/api/docs`).

The login page (`/rz-admin/login`, route `roadiz_api_login`) and the logout (`/rz-admin/logout` with a CSRF
token, route `roadiz_api_logout`) only exist when `RoadizRozierBundle` is **not** registered and `roadiz_api.admin.enabled` is
`true`. With `RoadizRozierBundle`, nothing changes.

The page only takes a username and a password, then the code of
[two-factor authentication](./two-factor-bundle.md) when the account uses it. It has no password reset, no single
sign-on, no login link and no "Keep me logged in" option: create accounts and change passwords with the
[console commands](../security/user-services.md#console-commands) or the admin API.

## Removing the back-office

1. In `config/bundles.php`, remove `RZ\Roadiz\RozierBundle\RoadizRozierBundle`.
2. In `config/routes.yaml`, remove the import of `@RoadizRozierBundle/config/routing.yaml`, and the routes of your own
   back-office pages.
3. Remove `config/packages/roadiz_rozier.yaml`, and the `OPEN_ID_*` and `DEEPL_API_KEY` environment variables if
   nothing else uses them.
4. In `config/packages/security.yaml`, remove everything that comes from the back-office:
   - the `openid_user_provider` provider, and its entry in the `all_users` chain;
   - on the `main` firewall: `RozierAuthenticator` (`custom_authenticator` and `entry_point`),
     `roadiz_rozier.open_id.authenticator`, `login_link` (its success handler goes to the back-office home page) and
     the `logoutPage` route.
5. Remove your own classes and templates that extend the ones of `RoadizRozierBundle`.
6. Clear the cache, then check that the container compiles in every environment: `bin/console cache:clear --env=prod`.

## Security configuration

This is a complete `security.yaml`. Remove the blocks marked "Only with …" when your project does not use that bundle,
and keep `roadiz_api.admin.enabled: true` in every environment that uses this file: the `main` firewall sends visitors to
a login page that does not exist otherwise.

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'

    providers:
        jwt:
            lexik_jwt: ~
        roadiz_user_provider:
            entity:
                class: RZ\Roadiz\CoreBundle\Entity\User
                property: username

    firewalls:
        dev:
            pattern: ^/(_(profiler|wdt)|css|images|js)/
            security: false

        # Public API: JWT login
        api_login:
            pattern: ^/api/token
            stateless: true
            provider: roadiz_user_provider
            user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
            login_throttling:
                max_attempts: 3
            json_login:
                check_path: /api/token
                username_path: username
                password_path: password
                success_handler: lexik_jwt_authentication.handler.authentication_success
                failure_handler: lexik_jwt_authentication.handler.authentication_failure

        # Admin API: password login (POST /api/cli/token) for a personal token
        api_cli:
            pattern: ^/api/cli/
            stateless: true
            provider: roadiz_user_provider
            user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
            login_throttling:
                max_attempts: 3
            json_login:
                check_path: /api/cli/token
                username_path: username
                password_path: password
                success_handler: RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler
                failure_handler: RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler

        # Admin API: personal API tokens (rzp_…) only, no JWT, no session
        api_admin:
            pattern: ^/api/admin/
            stateless: true
            provider: roadiz_user_provider
            user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
            access_token:
                token_handler: RZ\Roadiz\ApiBundle\Security\ApiTokenHandler

        # Public API
        api:
            pattern: ^/api
            stateless: true
            provider: jwt
            jwt: ~
            # Only with RoadizUserBundle
            login_link:
                check_route: public_login_link_check
                check_post_only: true
                success_handler: lexik_jwt_authentication.handler.authentication_success
                failure_handler: lexik_jwt_authentication.handler.authentication_failure
                signature_properties: [ 'email', 'password' ]
                lifetime: 600
                max_uses: 10

        assets:
            pattern: ^/assets
            stateless: true
            security: false
        healthCheck:
            pattern: ^/health-check$
            stateless: true
            security: false

        # Session of the token pages, the consent page and the admin API documentation
        main:
            lazy: true
            provider: roadiz_user_provider
            user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
            custom_authenticator: RZ\Roadiz\ApiBundle\Security\StandaloneLoginAuthenticator
            entry_point: RZ\Roadiz\ApiBundle\Security\StandaloneLoginAuthenticator
            login_throttling:
                max_attempts: 3
            logout:
                path: roadiz_api_logout
                target: roadiz_api_login
                enable_csrf: true
                csrf_token_id: roadiz_api_logout
            # Only with RoadizTwoFactorBundle
            two_factor:
                auth_form_path: 2fa_login
                check_path: 2fa_login_check

    # Only the first rule that matches is used
    access_control:
        - { path: ^/rz-admin/login$, roles: PUBLIC_ACCESS }
        - { path: ^/rz-admin/logout$, roles: PUBLIC_ACCESS }
        - { path: ^/rz-admin, roles: ROLE_BACKEND_USER }
        # Only with RoadizTwoFactorBundle
        - { path: ^/2fa, roles: IS_AUTHENTICATED_2FA_IN_PROGRESS }
        - { path: ^/api/cli/token$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/token/exchange$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/token/rotate$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/token/refresh$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/, roles: ROLE_BACKEND_USER }
        # Signed, short-lived preview URLs of private images
        - { path: ^/api/admin/documents/[0-9]+/preview$, roles: PUBLIC_ACCESS }
        - { path: ^/api/admin/, roles: ROLE_BACKEND_USER }
        - { path: ^/api/token, roles: PUBLIC_ACCESS }
        - { path: "^/api/custom_forms/(?:[0-9]+)/post", methods: [ POST ], roles: PUBLIC_ACCESS }
        # Only with RoadizUserBundle
        - { path: "^/api/users/signup", methods: [ POST ], roles: PUBLIC_ACCESS }
        - { path: "^/api/users/password_request", methods: [ POST ], roles: PUBLIC_ACCESS }
        - { path: "^/api/users/password_reset", methods: [ PUT ], roles: PUBLIC_ACCESS }
        - { path: "^/api/users", methods: [ GET, PUT, PATCH, POST ], roles: ROLE_USER }
        - { path: ^/api, roles: ROLE_BACKEND_USER, methods: [ POST, PUT, PATCH, DELETE ] }
```

`StandaloneLoginAuthenticator` shares its behaviour with the login of the back-office: CSRF token, last login date, log of
failed logins, and a return to the requested page only. Keep `login_throttling` and `user_checker`: they limit the
attempts and refuse disabled, locked and expired accounts. The role hierarchy
(`config/packages/role_hierarchy.yaml`) does not change.

::: tip
To use your own login page instead, replace `StandaloneLoginAuthenticator` on the `main` firewall, and the `target` of
its `logout` block. Keep the other keys of this block: the "Log out" button of the pages uses them.
Sessions still need a `User` entity with `ROLE_BACKEND_USER` to open these pages.
:::
