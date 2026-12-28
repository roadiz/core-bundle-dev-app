-- State of 2.7-data.sql once upgraded: returns the name of each failed check, nothing when all pass.
SELECT failed FROM (
    SELECT 'published nodes are kept' AS failed, (SELECT COUNT(*) FROM nodes WHERE id IN (1, 2, 3)) = 3 AS passed
    UNION ALL SELECT 'trash is emptied, children included', (SELECT COUNT(*) FROM nodes) = 3 AND (SELECT COUNT(*) FROM nodes_sources) = 4
    UNION ALL SELECT 'accents are kept', (SELECT content FROM nodes_sources WHERE id = 2) = 'Bienvenue à tous'
    UNION ALL SELECT 'unpublished_at is kept', (SELECT unpublished_at FROM nodes_sources WHERE id = 4) = '2036-01-01 10:00:00'
    UNION ALL SELECT 'url alias and redirection are kept', (SELECT COUNT(*) FROM url_aliases) = 1 AND (SELECT ns_id FROM redirections WHERE id = 1) = 4
    UNION ALL SELECT 'user chroot is kept', (SELECT chroot_id FROM users WHERE id = 2) = 2
    UNION ALL SELECT 'user group is kept', (SELECT COUNT(*) FROM users_groups WHERE user_id = 2 AND group_id = 1) = 1
    UNION ALL SELECT 'node tag is kept', (SELECT HEX(id) FROM nodes_tags WHERE node_id = 3 AND tag_id = 2) = '018F0000000070008000000000000001'
    UNION ALL SELECT 'documents are kept', (SELECT COUNT(*) FROM documents) = 2 AND (SELECT COUNT(*) FROM nodes_sources_documents) = 1
    UNION ALL SELECT 'custom form answer is kept', (SELECT value FROM custom_form_field_attributes WHERE id = 2) = 'Un message accentué'
    UNION ALL SELECT 'custom form answer has no locale', (SELECT COUNT(*) FROM custom_form_answers WHERE id = 1 AND locale IS NULL AND processed_at IS NULL) = 1
    UNION ALL SELECT 'oldest attribute translation is kept', (SELECT GROUP_CONCAT(id ORDER BY id) FROM attribute_value_translations) = '1,3'
    UNION ALL SELECT 'setting is kept and not secret', (SELECT value FROM settings WHERE id = 1 AND secret = 0) = 'Upgraded site'
    UNION ALL SELECT 'realms are kept', (SELECT COUNT(*) FROM realms_nodes WHERE realm_id = 1) = 2 AND (SELECT COUNT(*) FROM realms_users) = 1
    UNION ALL SELECT 'webhook is kept', (SELECT uri FROM webhooks WHERE id = UNHEX('018F0000000070008000000000000002')) = 'https://example.org/hook'
    UNION ALL SELECT 'log has the real entity class', (SELECT entity_class FROM log WHERE id = 1) = 'RZ\\Roadiz\\CoreBundle\\Entity\\NodesSources'
    UNION ALL SELECT 'other log entries are unchanged', (SELECT entity_class FROM log WHERE id = 2) = 'RZ\\Roadiz\\CoreBundle\\Entity\\Tag'
    UNION ALL SELECT 'version data is JSON', (SELECT JSON_VALUE(data, '$.title') FROM user_log_entries WHERE id = 1) = 'Café'
    UNION ALL SELECT 'version dates are JSON', (SELECT JSON_VALUE(data, '$.publishedAt.date') FROM user_log_entries WHERE id = 1) = '2026-01-01 10:00:00.000000'
    UNION ALL SELECT 'version dates have no PHP class', (SELECT COUNT(*) FROM user_log_entries WHERE data LIKE '%PHP_Incomplete%') = 0
    UNION ALL SELECT 'empty version data stays empty', (SELECT COUNT(*) FROM user_log_entries WHERE id = 3 AND data IS NULL) = 1
    UNION ALL SELECT 'corrupted version data is null', (SELECT JSON_TYPE(data) FROM user_log_entries WHERE id = 4) = 'NULL'
    UNION ALL SELECT 'API token belongs to the 2.7 editor', (SELECT COUNT(*) FROM api_tokens WHERE user_id = 2) = 1
    UNION ALL SELECT 'created user is a super admin', (SELECT user_roles FROM users WHERE username = 'upgrade') LIKE '%ROLE_SUPERADMIN%'
) checks WHERE passed IS NOT TRUE
