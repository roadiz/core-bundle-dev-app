Roadiz API bundle
=================

**Optional REST API administration surface for Roadiz v2**

The administration surface (`/api/admin/*`, `/api/cli/*`) is opt-in and disabled
by default. While `roadiz_api.admin.enabled` is `false`, the bundle registers no
API resource and no route.

```yaml
# config/routes.yaml
roadiz_api:
    resource: .
    type: roadiz_api
```

Enabling the surface requires the `api_cli` (password login `POST /api/cli/token`,
browser login code exchange `POST /api/cli/token/exchange`, token rotation of browser
applications `POST /api/cli/token/refresh` and `POST /api/cli/token/rotate`) and `api_admin` (personal
tokens only) firewalls, declared before `api` in
`security.yaml`: see the `roadiz/api-bundle` section of Roadiz `UPGRADE.md`. The
container does not compile otherwise.

Resources
---------

 * [Documentation](https://docs.roadiz.io/developer/optional-bundles/api-bundle)
 * [Report issues](https://github.com/roadiz/core-bundle-dev-app/issues) and
   [send Pull Requests](https://github.com/roadiz/core-bundle-dev-app/pulls)
   in the [main Roadiz repository](https://github.com/roadiz/core-bundle-dev-app)
