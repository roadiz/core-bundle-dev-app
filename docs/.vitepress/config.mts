import { fileURLToPath } from 'node:url';
import {defineConfig, loadEnv} from 'vitepress'

export default ({ mode }) => {
    const env = loadEnv(mode, fileURLToPath(new URL('../', import.meta.url)));

    /**
     * Use VITE_CONFIG_BASE to deploy in a subdirectory.
     */

    return defineConfig({
        title: env.VITE_CONFIG_BASE
            ? "Roadiz Documentation (" + env.VITE_CONFIG_BASE + ")"
            : "Roadiz Documentation",
        description: env.VITE_CONFIG_BASE
            ? "Roadiz Documentation (" + env.VITE_CONFIG_BASE + ")"
            : "Roadiz Documentation",
        base: env.VITE_CONFIG_BASE ? "/" + env.VITE_CONFIG_BASE + "/" : "/",
        outDir: env.VITE_CONFIG_BASE
            ? "./.vitepress/dist/" + env.VITE_CONFIG_BASE
            : "./.vitepress/dist",
        cacheDir: env.VITE_CONFIG_BASE
            ? "./.vitepress/cache/" + env.VITE_CONFIG_BASE
            : "./.vitepress/cache",
        lastUpdated: true,
        head: [["link", { rel: "icon", href: "/favicon.ico" }]],
        themeConfig: {
            siteTitle: "Roadiz",
            logo: "/Roadiz_White.jpg",

            nav: [
                {
                    text: "Versions",
                    items: [
                        {
                            text: "Latest",
                            link: "https://docs.roadiz.io/",
                        },
                        {
                            text: "Develop",
                            link: "https://docs.roadiz.io/develop/",
                        },
                    ],
                },
                {
                    text: "Other documentation",
                    items: [
                        {
                            text: "Project changelog",
                            link: "https://github.com/roadiz/core-bundle-dev-app/blob/develop/CHANGELOG.md",
                        },
                        {
                            text: "Upgrade notes",
                            link: "https://github.com/roadiz/core-bundle-dev-app/blob/develop/UPGRADE.md",
                        },
                    ],
                },
                {
                    text: "Built by Rezo Zero",
                    link: "https://www.rezo-zero.com/",
                },
            ],

            search: {
                provider: "local",
            },

            sidebar: [
                {
                    text: "Developer",
                    items: [
                        {
                            text: "Requirements",
                            link: "/developer/first-steps/requirements",
                        },
                        {
                            text: "Installation",
                            link: "/developer/first-steps/installation",
                        },
                        {
                            text: "Configuration",
                            link: "/developer/first-steps/manual_config",
                        },
                        {
                            text: "Upgrading",
                            link: "/developer/first-steps/upgrading",
                        },
                        {
                            text: "Upgrading to 2.8",
                            link: "/developer/upgrade/2.8",
                        },
                        {
                            text: "Node system",
                            collapsed: true,
                            items: [
                                {
                                    text: "Introduction",
                                    link: "/developer/nodes-system/intro",
                                },
                                {
                                    text: "Nodes",
                                    link: "/developer/nodes-system/nodes",
                                },
                                {
                                    text: "Managing node-types",
                                    link: "/developer/nodes-system/node_types",
                                },
                                {
                                    text: "Node-type fields specifications",
                                    link: "/developer/nodes-system/node_type_fields",
                                },
                                {
                                    text: "Node-type decorators",
                                    link: "/developer/nodes-system/node_type_decorators",
                                },
                            ],
                        },
                        {
                            text: "Building headless websites using API",
                            collapsed: true,
                            items: [
                                {
                                    text: "Introduction",
                                    link: "/developer/api/intro",
                                },
                                {
                                    text: "Exposing node types",
                                    link: "/developer/api/exposing_node_types",
                                },
                                {
                                    text: "Serialization",
                                    link: "/developer/api/serialization",
                                },
                                {
                                    text: "Web response",
                                    link: "/developer/api/web_response",
                                },
                                {
                                    text: "Live preview",
                                    link: "/developer/api/live_preview",
                                },
                            ],
                        },
                        {
                            text: "Building classic websites using Twig",
                            link: "/developer/twig/intro",
                        },
                        {
                            text: "Security",
                            link: "/developer/security/security",
                        },
                        {
                            text: "User and group services",
                            link: "/developer/security/user-services",
                        },
                        { text: "Realms", link: "/developer/security/realms" },
                        {
                            text: "Tag system",
                            collapsed: true,
                            items: [
                                {
                                    text: "Tags",
                                    link: "/developer/tags-system/",
                                },
                                {
                                    text: "Tag services",
                                    link: "/developer/tags-system/application-services",
                                },
                            ],
                        },
                        {
                            text: "Documents system",
                            collapsed: true,
                            items: [
                                {
                                    text: "Documents",
                                    link: "/developer/documents-system/",
                                },
                                {
                                    text: "Document and folder services",
                                    link: "/developer/documents-system/application-services",
                                },
                            ],
                        },
                        {
                            text: "Site configuration services",
                            link: "/developer/site-configuration/application-services",
                        },
                        { text: "Attributes", link: "/developer/attributes/" },
                        {
                            text: "Custom form and attribute services",
                            link: "/developer/forms/application-services",
                        },
                        {
                            text: "Forms",
                            collapsed: true,
                            items: [
                                {
                                    text: "Contact forms",
                                    link: "/developer/forms/contact_forms",
                                },
                                {
                                    text: "Custom forms",
                                    link: "/developer/forms/custom_forms",
                                },
                            ],
                        },
                        {
                            text: "Solr search engine",
                            link: "/developer/first-steps/use_apache_solr",
                        },
                        {
                            text: "Infrastructure",
                            link: "/developer/infrastructure/infrastructure",
                        },
                        {
                            text: "Optional bundles",
                            collapsed: true,
                            items: [
                                {
                                    text: "Introduction",
                                    link: "/developer/optional-bundles/",
                                },
                                {
                                    text: "API Bundle",
                                    link: "/developer/optional-bundles/api-bundle",
                                },
                                {
                                    text: "Building a back-office client",
                                    link: "/developer/optional-bundles/api-bundle-backoffice-client",
                                },
                                {
                                    text: "Without the back-office",
                                    link: "/developer/optional-bundles/api-bundle-without-rozier",
                                },
                                {
                                    text: "Command line",
                                    link: "/developer/optional-bundles/cli",
                                },
                                {
                                    text: "Solr Bundle",
                                    link: "/developer/optional-bundles/solr-bundle",
                                },
                                {
                                    text: "Two-Factor Authentication Bundle",
                                    link: "/developer/optional-bundles/two-factor-bundle",
                                },
                                {
                                    text: "User Bundle",
                                    link: "/developer/optional-bundles/user-bundle",
                                },
                            ],
                        },
                        {
                            text: "Extending Roadiz",
                            collapsed: false,
                            items: [
                                {
                                    text: "Roadiz events",
                                    link: "/extensions/events",
                                },
                                {
                                    text: "Extension examples",
                                    link: "/extensions/extending_roadiz",
                                },
                                {
                                    text: "Add a back-office entry for a shadow container",
                                    link: "/extensions/custom_backoffice_entry",
                                },
                                {
                                    text: "Extending Solr indexation",
                                    link: "/extensions/extending_solr",
                                },
                                {
                                    text: "Entity thumbnails",
                                    link: "/extensions/entity-thumbnail",
                                },
                                {
                                    text: "Translate Assistant",
                                    link: "/extensions/translate-assistant",
                                },
                                {
                                    text: "Custom forms webhooks",
                                    link: "/extensions/webhook-system",
                                },
                            ],
                        },
                        {
                            text: "Contributing",
                            link: "/developer/contributing/contributing",
                        },
                        {
                            text: "Troubleshooting",
                            link: "/developer/troubleshooting/troubleshooting",
                        },
                    ],
                },
                {
                    text: "User",
                    collapsed: false,
                    items: [
                        { text: "Introduction", link: "/user/intro" },
                        {
                            text: "Se connecter au back office",
                            link: "/user/connecter_au_back_office",
                        },
                        {
                            text: "Édition des contenus",
                            link: "/user/edition_des_contenus",
                        },
                        {
                            text: "Gérer les médias",
                            link: "/user/gerer_les_medias",
                        },
                        {
                            text: "Dossiers de documents",
                            link: "/user/dossiers_de_documents",
                        },
                        { text: "Étiquettes", link: "/user/etiquettes" },
                        {
                            text: "Syntaxe Markdown",
                            link: "/user/syntaxe_markdown",
                        },
                        {
                            text: "Gérer les comptes",
                            link: "/user/gerer_les_comptes",
                        },
                        {
                            text: "Formulaires personnalisés",
                            link: "/user/formulaires_personnalises",
                        },
                        {
                            text: "États (publié, dépublié, caché)",
                            link: "/user/etats",
                        },
                        {
                            text: "Visualisation et Prévisualisation",
                            link: "/user/visualisation_et_previsualisation",
                        },
                    ],
                },
            ],

            editLink: {
                pattern:
                    "https://github.com/roadiz/core-bundle-dev-app/edit/develop/docs/:path",
                text: "Edit this page on GitHub",
            },

            socialLinks: [
                { icon: "github", link: "https://github.com/roadiz" },
            ],

            footer: {
                copyright:
                    "Roadiz is proudly maintained by Rezo Zero Team. © Copyright 2013-present, Ambroise Maupate, Julien Blanchet.",
            },
        },
    });
}
