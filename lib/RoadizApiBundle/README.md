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

Resources
---------

 * [Report issues](https://github.com/roadiz/core-bundle-dev-app/issues) and
   [send Pull Requests](https://github.com/roadiz/core-bundle-dev-app/pulls)
   in the [main Roadiz repository](https://github.com/roadiz/core-bundle-dev-app)
