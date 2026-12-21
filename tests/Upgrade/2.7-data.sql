-- Invented rows of a Roadiz 2.7 database, imported after 2.7-schema.sql with foreign keys checked. Edited by hand:
-- when a migration transforms data, add the rows here and what they must become in assertions.sql.

INSERT INTO translations (id, locale, name, default_translation, available, created_at, updated_at) VALUES
    (1, 'en', 'English', 1, 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
    (2, 'fr', 'Français', 0, 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00');

INSERT INTO nodes (id, parent_node_id, node_name, home, status, children_order, children_order_direction, position, created_at, updated_at, nodetype_name) VALUES
    (1, NULL, 'home', 1, 30, 'position', 'ASC', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00', 'Page'),
    (2, 1, 'news', 0, 30, 'position', 'ASC', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00', 'ArticleContainer'),
    (3, 2, 'expiring-article', 0, 30, 'position', 'ASC', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00', 'Article'),
    -- Trash: a deleted node and its child.
    (4, 1, 'deleted-page', 0, 50, 'position', 'ASC', 2, '2026-01-01 10:00:00', '2026-01-01 10:00:00', 'Page'),
    (5, 4, 'deleted-child', 0, 50, 'position', 'ASC', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00', 'Article');

-- unpublished_at was a field of the Article node-type, it is a built-in column in 2.8.
INSERT INTO nodes_sources (id, node_id, translation_id, title, published_at, unpublished_at, meta_title, meta_description, discr, content, settings) VALUES
    (1, 1, 1, 'Home', '2026-01-01 10:00:00', NULL, '', '', 'page', 'Welcome', NULL),
    (2, 1, 2, 'Accueil', '2026-01-01 10:00:00', NULL, '', '', 'page', 'Bienvenue à tous', NULL),
    (3, 2, 1, 'News', '2026-01-01 10:00:00', NULL, '', '', 'articlecontainer', NULL, NULL),
    (4, 3, 1, 'Expiring article', '2026-01-01 10:00:00', '2036-01-01 10:00:00', '', '', 'article', 'Article content', NULL),
    (5, 4, 1, 'Deleted page', '2026-01-01 10:00:00', NULL, '', '', 'page', NULL, NULL),
    (6, 5, 1, 'Deleted child', '2026-01-01 10:00:00', NULL, '', '', 'article', NULL, NULL);
INSERT INTO url_aliases (id, ns_id, alias) VALUES (1, 3, 'latest-news'), (2, 5, 'deleted-alias');
INSERT INTO redirections (id, ns_id, query, redirectUri, type, created_at, updated_at) VALUES
    (1, 4, '/old-article', NULL, 301, '2026-01-01 10:00:00', '2026-01-01 10:00:00');

-- '!' is not a password hash: nobody can log in with these accounts.
INSERT INTO users (id, chroot_id, username, email, password, enabled, user_roles, created_at, updated_at) VALUES
    (1, NULL, 'admin', 'admin@example.org', '!', 1, '["ROLE_BACKEND_USER", "ROLE_SUPERADMIN"]', '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
    (2, 2, 'editor', 'editor@example.org', '!', 1, '[]', '2026-01-01 10:00:00', '2026-01-01 10:00:00');
INSERT INTO usergroups (id, name, group_roles) VALUES (1, 'Editors', '["ROLE_BACKEND_USER", "ROLE_ACCESS_NODES"]');
INSERT INTO users_groups (user_id, group_id) VALUES (2, 1);

INSERT INTO tags (id, parent_tag_id, tag_name, position, created_at, updated_at) VALUES
    (1, NULL, 'topics', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
    (2, 1, 'culture', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00');
INSERT INTO tags_translations (id, tag_id, translation_id, name) VALUES (1, 1, 1, 'Topics'), (2, 2, 1, 'Culture');
INSERT INTO nodes_tags (id, node_id, tag_id, position) VALUES (UNHEX('018F0000000070008000000000000001'), 3, 2, 1);

INSERT INTO folders (id, folder_name, position, created_at, updated_at) VALUES (1, 'pictures', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00');
INSERT INTO folders_translations (id, folder_id, translation_id, name) VALUES (1, 1, 1, 'Pictures');
INSERT INTO documents (id, filename, mime_type, folder, private, imageWidth, imageHeight, hotspot, created_at, updated_at) VALUES
    (1, 'picture.jpg', 'image/jpeg', 'aaaa0001', 0, 800, 600, '{"x": 0.5, "y": 0.25}', '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
    (2, 'contract.pdf', 'application/pdf', 'aaaa0002', 1, 0, 0, NULL, '2026-01-01 10:00:00', '2026-01-01 10:00:00');
INSERT INTO documents_translations (id, translation_id, document_id, name) VALUES (1, 1, 1, 'A picture');
INSERT INTO documents_folders (folder_id, document_id) VALUES (1, 1);
INSERT INTO nodes_sources_documents (id, ns_id, document_id, position, field_name) VALUES (1, 1, 1, 1, 'images'), (2, 5, 1, 1, 'images');

INSERT INTO custom_forms (id, name, display_name, email, webhook_extra_config, created_at, updated_at) VALUES
    (1, 'contact', 'Contact', 'contact@example.org', '{"list": 1}', '2026-01-01 10:00:00', '2026-01-01 10:00:00');
INSERT INTO custom_form_fields (id, custom_form_id, name, label, type, field_required, group_name, group_name_canonical, position) VALUES
    (1, 1, 'email', 'Email', 8, 1, 'Your details', 'your_details', 1),
    (2, 1, 'message', 'Message', 2, 0, NULL, NULL, 2);
INSERT INTO custom_form_answers (id, custom_form_id, ip, submitted_at) VALUES (1, 1, '192.0.2.1', '2026-01-02 10:00:00');
INSERT INTO custom_form_field_attributes (id, custom_form_answer_id, custom_form_field_id, value) VALUES
    (1, 1, 1, 'visitor@example.org'),
    (2, 1, 2, 'Un message accentué');
INSERT INTO nodes_custom_forms (id, node_id, custom_form_id, position, field_name) VALUES (1, 1, 1, 1, 'custom_form');

-- Two translations of the same value and language: 2.8 keeps the oldest one and adds a unique index.
INSERT INTO attributes (id, code, type) VALUES (1, 'material', 0);
INSERT INTO attribute_translations (id, attribute_id, translation_id, label, options) VALUES (1, 1, 1, 'Material', 'wood,steel');
INSERT INTO attribute_values (id, attribute_id, node_id, position) VALUES (1, 1, 3, 1);
INSERT INTO attribute_value_translations (id, attribute_value, translation_id, value) VALUES (1, 1, 1, 'Wood'), (2, 1, 1, 'Duplicate'), (3, 1, 2, 'Bois');

INSERT INTO settings_groups (id, name, in_menu) VALUES (1, 'Site', 1);
INSERT INTO settings (id, setting_group_id, name, value, type) VALUES (1, 1, 'site_name', 'Upgraded site', 0);

INSERT INTO realms (id, type, name, plain_password, serialization_group, behaviour, role) VALUES
    (1, 'plain_password', 'Members', 'not-a-secret', 'realm_a', 'deny', NULL),
    (2, 'bearer_user', 'Staff', NULL, 'realm_b', 'hide_blocks', NULL);
INSERT INTO realms_users (realm_id, user_id) VALUES (2, 2);
INSERT INTO realms_nodes (id, node_id, realm_id, inheritance_type) VALUES (1, 2, 1, 'root'), (2, 3, 1, 'auto');

INSERT INTO webhooks (id, message_type, uri, payload, throttleSeconds, automatic, root_node, description, created_at, updated_at) VALUES
    (UNHEX('018F0000000070008000000000000002'), 'RZ\\Roadiz\\CoreBundle\\Webhook\\Message\\GenericJsonPostMessageInterface', 'https://example.org/hook', '{"ref": "main"}', 60, 0, 1, 'Build', '2026-01-01 10:00:00', '2026-01-01 10:00:00');

-- 2.7 stores the class of Doctrine proxies as is.
INSERT INTO log (id, user_id, username, message, level, datetime, channel, entity_class, entity_id) VALUES
    (1, '1', 'admin', 'Article updated', 200, '2026-01-02 10:00:00', 'doctrine', 'Proxies\\__CG__\\RZ\\Roadiz\\CoreBundle\\Entity\\NodesSources', '4'),
    (2, '1', 'admin', 'Tag updated', 200, '2026-01-02 10:00:00', 'doctrine', 'RZ\\Roadiz\\CoreBundle\\Entity\\Tag', '2');

-- 2.7 stores versions as PHP-serialized arrays, dates as objects. The last one is truncated.
INSERT INTO user_log_entries (id, action, logged_at, object_id, object_class, version, data, username) VALUES
    (1, 'create', '2026-01-02 10:00:00', '4', 'App\\GeneratedEntity\\NSArticle', 1, 'a:2:{s:5:"title";s:5:"Café";s:11:"publishedAt";O:8:"DateTime":3:{s:4:"date";s:26:"2026-01-01 10:00:00.000000";s:13:"timezone_type";i:3;s:8:"timezone";s:3:"UTC";}}', 'admin'),
    (2, 'update', '2026-01-03 10:00:00', '4', 'App\\GeneratedEntity\\NSArticle', 2, 'a:1:{s:5:"title";s:16:"Expiring article";}', 'admin'),
    (3, 'remove', '2026-01-03 10:00:00', '9', 'App\\GeneratedEntity\\NSArticle', 1, NULL, 'admin'),
    (4, 'update', '2026-01-03 10:00:00', '1', 'App\\GeneratedEntity\\NSPage', 1, 'a:1:{s:5:"title";s:40:"Trunc', 'admin');
