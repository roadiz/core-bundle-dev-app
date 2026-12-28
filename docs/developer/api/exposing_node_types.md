---
title: Exposing node-types
---

# Exposing node types

All resources configuration files are located in `./config/api_resources` folder.

Here is an example of API resource for a `Page` node-type, you'll find default `operations`.

``` yaml
resources:
    App\GeneratedEntity\NSPage:
        types:
            - Page
        operations:
            ApiPlatform\Metadata\GetCollection:
                method: GET
                shortName: Page
                normalizationContext:
                    enable_max_depth: true
                    groups:
                        - nodes_sources_base
                        - nodes_sources_default
                        - urls
                        - tag_base
                        - translation_base
                        - document_display
                        - document_thumbnails
                        - document_display_sources
                        - nodes_sources_images
                        - nodes_sources_boolean
            _api_page_archives:
                method: GET
                class: ApiPlatform\Metadata\GetCollection
                shortName: Page
                uriTemplate: /pages/archives
                extraProperties:
                    archive_enabled: true
                openapi:
                    summary: 'Retrieve all Page ressources archives months and years'
            ApiPlatform\Metadata\Get:
                method: GET
                shortName: Page
                normalizationContext:
                    groups:
                        - nodes_sources
                        - urls
                        - tag_base
                        - translation_base
                        - document_display
                        - document_thumbnails
                        - document_display_sources
                        - nodes_sources_images
                        - nodes_sources_boolean
```

To automatically generate your resources YAML configuration files, execute the following CLI command:

``` shell
bin/console generate:api-resources
```

Existing resource files are never overwritten, so you can customize them (add serialization groups, operations…).
When an existing file differs from the generated configuration, the command keeps it untouched and prints a unified
diff instead. Review it and merge the changes you need by hand, or run `bin/console generate:api-resources --force`
to overwrite customized files with the generated configuration.

::: tip
New node-type fields are exposed on item operations (`nodes_sources` group) without regenerating anything. A field
in a **new field group** is only listed in collection operations once its `nodes_sources_<group>` serialization group
is added to the resource file: check the diff after adding one.
:::

If you manage your node-types from your back office, new node-types configuration files will be generated automatically in the `./config/api_resources` folder.

If you manage your node-types by importing `.json` files, do not forget to execute `bin/console app:migrate` to generate both entities and api-resources.
