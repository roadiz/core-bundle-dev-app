-- Schema and executed migrations of a Roadiz 2.7 database. Generated, do not edit: see upgrade.sh.
CREATE TABLE `attribute_group_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `attribute_group_id` int NOT NULL,
  `translation_id` int NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_5C704A6862D643B79CAA2B25` (`attribute_group_id`,`translation_id`),
  UNIQUE KEY `UNIQ_5C704A685E237E069CAA2B25` (`name`,`translation_id`),
  KEY `IDX_5C704A6862D643B7` (`attribute_group_id`),
  KEY `IDX_5C704A689CAA2B25` (`translation_id`),
  KEY `IDX_5C704A685E237E06` (`name`),
  CONSTRAINT `FK_5C704A6862D643B7` FOREIGN KEY (`attribute_group_id`) REFERENCES `attribute_groups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_5C704A689CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attribute_groups` (
  `id` int NOT NULL AUTO_INCREMENT,
  `canonical_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_D28C172A674D812` (`canonical_name`),
  KEY `IDX_D28C172A674D812` (`canonical_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attribute_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `attribute_id` int NOT NULL,
  `translation_id` int NOT NULL,
  `label` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `options` longtext COLLATE utf8mb4_unicode_ci COMMENT '(DC2Type:simple_array)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_4059D4A0B6E62EFA9CAA2B25` (`attribute_id`,`translation_id`),
  KEY `IDX_4059D4A0B6E62EFA` (`attribute_id`),
  KEY `IDX_4059D4A09CAA2B25` (`translation_id`),
  KEY `IDX_4059D4A0EA750E8` (`label`),
  CONSTRAINT `FK_4059D4A09CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_4059D4A0B6E62EFA` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attribute_value_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `translation_id` int NOT NULL,
  `attribute_value` int NOT NULL,
  `value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_1293849B9CAA2B25` (`translation_id`),
  KEY `IDX_1293849BFE4FBB82` (`attribute_value`),
  KEY `IDX_1293849B1D775834` (`value`),
  KEY `IDX_1293849B9CAA2B25FE4FBB82` (`translation_id`,`attribute_value`),
  CONSTRAINT `FK_1293849B9CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_1293849BFE4FBB82` FOREIGN KEY (`attribute_value`) REFERENCES `attribute_values` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attribute_values` (
  `id` int NOT NULL AUTO_INCREMENT,
  `attribute_id` int NOT NULL,
  `node_id` int NOT NULL,
  `position` double NOT NULL,
  `realm_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_184662BCB6E62EFA` (`attribute_id`),
  KEY `IDX_184662BC460D9FD7` (`node_id`),
  KEY `IDX_184662BCB6E62EFA460D9FD7` (`attribute_id`,`node_id`),
  KEY `idx_attribute_value_node_position` (`node_id`,`position`),
  KEY `idx_attribute_value_position` (`position`),
  KEY `IDX_184662BC9DFF5F89` (`realm_id`),
  CONSTRAINT `FK_184662BC460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_184662BC9DFF5F89` FOREIGN KEY (`realm_id`) REFERENCES `realms` (`id`) ON DELETE SET NULL,
  CONSTRAINT `FK_184662BCB6E62EFA` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attributes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `group_id` int DEFAULT NULL,
  `code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `searchable` tinyint(1) NOT NULL DEFAULT '0',
  `type` int NOT NULL,
  `color` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `realm_id` int DEFAULT NULL,
  `weight` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_319B9E7077153098` (`code`),
  KEY `IDX_319B9E7077153098` (`code`),
  KEY `IDX_319B9E708CDE5729` (`type`),
  KEY `IDX_319B9E7094CD8C0D` (`searchable`),
  KEY `IDX_319B9E70FE54D947` (`group_id`),
  KEY `IDX_319B9E709DFF5F89` (`realm_id`),
  KEY `IDX_319B9E707CD5541` (`weight`),
  KEY `IDX_319B9E70665648E9` (`color`),
  CONSTRAINT `FK_319B9E709DFF5F89` FOREIGN KEY (`realm_id`) REFERENCES `realms` (`id`) ON DELETE SET NULL,
  CONSTRAINT `FK_319B9E70FE54D947` FOREIGN KEY (`group_id`) REFERENCES `attribute_groups` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `attributes_documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `attribute_id` int NOT NULL,
  `document_id` int NOT NULL,
  `position` double NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_67CCC9E0B6E62EFA` (`attribute_id`),
  KEY `IDX_67CCC9E0C33F7837` (`document_id`),
  KEY `IDX_67CCC9E0462CE4F5` (`position`),
  KEY `IDX_67CCC9E0B6E62EFA462CE4F5` (`attribute_id`,`position`),
  CONSTRAINT `FK_67CCC9E0B6E62EFA` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_67CCC9E0C33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `custom_form_answers` (
  `id` int NOT NULL AUTO_INCREMENT,
  `custom_form_id` int NOT NULL,
  `ip` varchar(46) COLLATE utf8mb4_unicode_ci NOT NULL,
  `submitted_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_1A3BB12658AFF2B0` (`custom_form_id`),
  KEY `IDX_1A3BB126A5E3B32D` (`ip`),
  KEY `IDX_1A3BB1263182C73C` (`submitted_at`),
  KEY `answer_customform_submitted_at` (`custom_form_id`,`submitted_at`),
  CONSTRAINT `FK_1A3BB12658AFF2B0` FOREIGN KEY (`custom_form_id`) REFERENCES `custom_forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `custom_form_answers_documents` (
  `customformfieldattribute_id` int NOT NULL,
  `document_id` int NOT NULL,
  PRIMARY KEY (`customformfieldattribute_id`,`document_id`),
  KEY `IDX_E979F877C84CA2FC` (`customformfieldattribute_id`),
  KEY `IDX_E979F877C33F7837` (`document_id`),
  CONSTRAINT `FK_E979F877C33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_E979F877C84CA2FC` FOREIGN KEY (`customformfieldattribute_id`) REFERENCES `custom_form_field_attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `custom_form_field_attributes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `custom_form_answer_id` int NOT NULL,
  `custom_form_field_id` int NOT NULL,
  `value` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  KEY `IDX_B7133605F1D6C2D1` (`custom_form_answer_id`),
  KEY `IDX_B71336057F13CC0F` (`custom_form_field_id`),
  KEY `cffattribute_answer_field` (`custom_form_answer_id`,`custom_form_field_id`),
  CONSTRAINT `FK_B71336057F13CC0F` FOREIGN KEY (`custom_form_field_id`) REFERENCES `custom_form_fields` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_B7133605F1D6C2D1` FOREIGN KEY (`custom_form_answer_id`) REFERENCES `custom_form_answers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `custom_form_fields` (
  `id` int NOT NULL AUTO_INCREMENT,
  `custom_form_id` int NOT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `placeholder` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  `default_values` longtext COLLATE utf8mb4_unicode_ci,
  `type` smallint NOT NULL DEFAULT '0',
  `expanded` tinyint(1) NOT NULL DEFAULT '0',
  `field_required` tinyint(1) NOT NULL DEFAULT '0',
  `group_name` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `group_name_canonical` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `position` double NOT NULL,
  `autocomplete` varchar(18) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_4A3782EC5E237E0658AFF2B0` (`name`,`custom_form_id`),
  KEY `IDX_4A3782EC58AFF2B0` (`custom_form_id`),
  KEY `IDX_4A3782EC462CE4F5` (`position`),
  KEY `IDX_4A3782EC77792576` (`group_name`),
  KEY `IDX_4A3782EC8CDE5729` (`type`),
  KEY `cfield_customform_position` (`custom_form_id`,`position`),
  CONSTRAINT `FK_4A3782EC58AFF2B0` FOREIGN KEY (`custom_form_id`) REFERENCES `custom_forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `custom_forms` (
  `id` int NOT NULL AUTO_INCREMENT,
  `color` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `display_name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  `email` longtext COLLATE utf8mb4_unicode_ci,
  `open` tinyint(1) NOT NULL DEFAULT '1',
  `close_date` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `retention_time` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `webhook_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `webhook_provider` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `webhook_field_mapping` json DEFAULT NULL,
  `webhook_extra_config` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_3E32E39E5E237E06` (`name`),
  KEY `custom_form_created_at` (`created_at`),
  KEY `custom_form_updated_at` (`updated_at`),
  KEY `custom_form_webhook_enabled` (`webhook_enabled`),
  KEY `custom_form_webhook_provider` (`webhook_provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `doctrine_migration_versions` (
  `version` varchar(191) COLLATE utf8mb3_unicode_ci NOT NULL,
  `executed_at` datetime DEFAULT NULL,
  `execution_time` int DEFAULT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;
CREATE TABLE `documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `raw_document` int DEFAULT NULL,
  `original` int DEFAULT NULL,
  `raw` tinyint(1) NOT NULL DEFAULT '0',
  `embedId` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `embedPlatform` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filename` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mime_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `folder` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `private` tinyint(1) NOT NULL DEFAULT '0',
  `imageWidth` smallint NOT NULL DEFAULT '0',
  `imageHeight` smallint NOT NULL DEFAULT '0',
  `average_color` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `filesize` int DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `duration` int NOT NULL DEFAULT '0',
  `file_hash` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `file_hash_algorithm` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `copyright_valid_since` datetime DEFAULT NULL,
  `copyright_valid_until` datetime DEFAULT NULL,
  `image_crop_alignment` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hotspot` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_A2B072882F727085` (`original`),
  KEY `IDX_A2B072881AB3DB55` (`raw`),
  KEY `IDX_A2B07288D206C1D1` (`private`),
  KEY `IDX_A2B072881AB3DB55D206C1D1` (`raw`,`private`),
  KEY `IDX_A2B072882100AA2E` (`mime_type`),
  KEY `document_created_at` (`created_at`),
  KEY `document_updated_at` (`updated_at`),
  KEY `document_raw_created_at` (`raw`,`created_at`),
  KEY `document_embed_platform` (`embedPlatform`),
  KEY `document_filename` (`filename`),
  KEY `document_embed_id` (`embedId`),
  KEY `document_embed_platform_id` (`embedId`,`embedPlatform`),
  KEY `document_duration` (`duration`),
  KEY `document_filesize` (`filesize`),
  KEY `document_image_width` (`imageWidth`),
  KEY `document_image_height` (`imageHeight`),
  KEY `document_file_hash` (`file_hash`),
  KEY `document_hash_algorithm` (`file_hash_algorithm`),
  KEY `document_file_hash_algorithm` (`file_hash`,`file_hash_algorithm`),
  KEY `IDX_A2B0728826CBD5A5` (`raw_document`),
  CONSTRAINT `FK_A2B0728826CBD5A5` FOREIGN KEY (`raw_document`) REFERENCES `documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `FK_A2B072882F727085` FOREIGN KEY (`original`) REFERENCES `documents` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `documents_folders` (
  `folder_id` int NOT NULL,
  `document_id` int NOT NULL,
  PRIMARY KEY (`folder_id`,`document_id`),
  KEY `IDX_617BB29C162CB942` (`folder_id`),
  KEY `IDX_617BB29CC33F7837` (`document_id`),
  CONSTRAINT `FK_617BB29C162CB942` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`),
  CONSTRAINT `FK_617BB29CC33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `documents_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `translation_id` int NOT NULL,
  `document_id` int NOT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  `copyright` longtext COLLATE utf8mb4_unicode_ci,
  `external_url` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_5CD2F550C33F78379CAA2B25` (`document_id`,`translation_id`),
  KEY `IDX_5CD2F5509CAA2B25` (`translation_id`),
  KEY `IDX_5CD2F550C33F7837` (`document_id`),
  CONSTRAINT `FK_5CD2F5509CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_5CD2F550C33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `folders` (
  `id` int NOT NULL AUTO_INCREMENT,
  `parent_id` int DEFAULT NULL,
  `folder_name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `visible` tinyint(1) NOT NULL DEFAULT '1',
  `position` double NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  `color` varchar(7) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#000000',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_FE37D30F47BC5813` (`folder_name`),
  KEY `IDX_FE37D30F727ACA70` (`parent_id`),
  KEY `IDX_FE37D30F7AB0E859` (`visible`),
  KEY `IDX_FE37D30F462CE4F5` (`position`),
  KEY `IDX_FE37D30F8B8E8428` (`created_at`),
  KEY `IDX_FE37D30F43625D9F` (`updated_at`),
  KEY `folder_parent_position` (`parent_id`,`position`),
  KEY `IDX_FE37D30FEAD2C891` (`locked`),
  KEY `folder_visible_position` (`visible`,`position`),
  KEY `folder_parent_visible` (`parent_id`,`visible`),
  KEY `folder_parent_visible_position` (`parent_id`,`visible`,`position`),
  CONSTRAINT `FK_FE37D30F727ACA70` FOREIGN KEY (`parent_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `folders_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `folder_id` int NOT NULL,
  `translation_id` int NOT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_9F6A68B2162CB9429CAA2B25` (`folder_id`,`translation_id`),
  KEY `IDX_9F6A68B2162CB942` (`folder_id`),
  KEY `IDX_9F6A68B29CAA2B25` (`translation_id`),
  CONSTRAINT `FK_9F6A68B2162CB942` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_9F6A68B29CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `username` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` int NOT NULL,
  `datetime` datetime NOT NULL,
  `client_ip` varchar(46) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `channel` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `additional_data` json DEFAULT NULL,
  `entity_class` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entity_id` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_8F3F68C593F3C6CA` (`datetime`),
  KEY `IDX_8F3F68C59AEACC13` (`level`),
  KEY `IDX_8F3F68C5F85E0677` (`username`),
  KEY `IDX_8F3F68C5A2F98E47` (`channel`),
  KEY `log_username_datetime` (`username`,`datetime`),
  KEY `log_user_datetime` (`user_id`,`datetime`),
  KEY `log_level_datetime` (`level`,`datetime`),
  KEY `log_channel_datetime` (`channel`,`datetime`),
  KEY `IDX_8F3F68C541BF2C66` (`entity_class`),
  KEY `IDX_8F3F68C541BF2C6681257D5D` (`entity_class`,`entity_id`),
  KEY `log_entity_class_datetime` (`entity_class`,`datetime`),
  KEY `log_entity_class_id_datetime` (`entity_class`,`entity_id`,`datetime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `node_type_decorators` (
  `id` int NOT NULL AUTO_INCREMENT,
  `path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `property` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ntd_path` (`path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `parent_node_id` int DEFAULT NULL,
  `node_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dynamic_node_name` tinyint(1) NOT NULL DEFAULT '1',
  `home` tinyint(1) NOT NULL DEFAULT '0',
  `visible` tinyint(1) NOT NULL DEFAULT '1',
  `status` smallint NOT NULL DEFAULT '10',
  `ttl` int NOT NULL DEFAULT '0',
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  `hide_children` tinyint(1) NOT NULL DEFAULT '0',
  `children_order` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `children_order_direction` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL,
  `position` double NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `nodetype_name` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `shadow` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_1D3D05FC9987F390` (`node_name`),
  KEY `IDX_1D3D05FC3445EB91` (`parent_node_id`),
  KEY `IDX_1D3D05FC7AB0E859` (`visible`),
  KEY `IDX_1D3D05FC7B00651C` (`status`),
  KEY `IDX_1D3D05FCEAD2C891` (`locked`),
  KEY `IDX_1D3D05FC462CE4F5` (`position`),
  KEY `IDX_1D3D05FC8B8E8428` (`created_at`),
  KEY `IDX_1D3D05FC43625D9F` (`updated_at`),
  KEY `IDX_1D3D05FC50E2D3D2` (`hide_children`),
  KEY `IDX_1D3D05FC9987F3907B00651C` (`node_name`,`status`),
  KEY `IDX_1D3D05FC7AB0E8597B00651C` (`visible`,`status`),
  KEY `node_visible_status_parent` (`visible`,`status`,`parent_node_id`),
  KEY `node_visible_parent` (`visible`,`parent_node_id`),
  KEY `IDX_1D3D05FC71D60CD0` (`home`),
  KEY `node_status_parent` (`status`,`parent_node_id`),
  KEY `node_visible_parent_position` (`visible`,`parent_node_id`,`position`),
  KEY `node_status_visible_parent_position` (`status`,`visible`,`parent_node_id`,`position`),
  KEY `node_parent_position` (`parent_node_id`,`position`),
  KEY `node_ntname` (`nodetype_name`),
  KEY `node_ntname_status` (`nodetype_name`,`status`),
  KEY `node_ntname_status_parent` (`nodetype_name`,`status`,`parent_node_id`),
  KEY `node_ntname_status_parent_position` (`nodetype_name`,`status`,`parent_node_id`,`position`),
  KEY `node_shadow` (`shadow`),
  CONSTRAINT `FK_1D3D05FC3445EB91` FOREIGN KEY (`parent_node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes_custom_forms` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_id` int NOT NULL,
  `custom_form_id` int NOT NULL,
  `position` double NOT NULL,
  `field_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_4D401A0C460D9FD7` (`node_id`),
  KEY `IDX_4D401A0C58AFF2B0` (`custom_form_id`),
  KEY `IDX_4D401A0C462CE4F5` (`position`),
  KEY `customform_node_position` (`node_id`,`position`),
  KEY `customform_node_field_position` (`node_id`,`field_name`,`position`),
  CONSTRAINT `FK_4D401A0C460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_4D401A0C58AFF2B0` FOREIGN KEY (`custom_form_id`) REFERENCES `custom_forms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes_sources` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_id` int NOT NULL,
  `translation_id` int NOT NULL,
  `title` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `meta_title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `meta_description` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `discr` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `no_index` tinyint(1) NOT NULL DEFAULT '0',
  `main_user_id` int DEFAULT NULL,
  `content` longtext COLLATE utf8mb4_unicode_ci,
  `boolean_field` tinyint(1) DEFAULT '0',
  `sub_title` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `over_title` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sticky` tinyint(1) DEFAULT '0',
  `stickytest` tinyint(1) DEFAULT '0',
  `amount` decimal(18,3) DEFAULT NULL,
  `email_test` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `settings` json DEFAULT NULL,
  `folder` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `country` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `geolocation` json DEFAULT NULL,
  `multi_geolocation` json DEFAULT NULL,
  `layout` varchar(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `link_external_url` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `number` int DEFAULT NULL,
  `realm_b_secret` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `realm_a_secret` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `price` int DEFAULT NULL,
  `vat` decimal(18,3) DEFAULT NULL,
  `unpublished_at` datetime DEFAULT NULL,
  `listing_count` int DEFAULT NULL,
  `only_on_webresponse` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contenttest` longtext COLLATE utf8mb4_unicode_ci,
  `css` longtext COLLATE utf8mb4_unicode_ci,
  `yaml` longtext COLLATE utf8mb4_unicode_ci,
  `json` longtext COLLATE utf8mb4_unicode_ci,
  `contacts` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_7C7DED6D460D9FD79CAA2B25` (`node_id`,`translation_id`),
  KEY `IDX_7C7DED6D460D9FD7` (`node_id`),
  KEY `IDX_7C7DED6D9CAA2B25` (`translation_id`),
  KEY `IDX_7C7DED6D4AD26064` (`discr`),
  KEY `ns_discr_translation` (`discr`,`translation_id`),
  KEY `IDX_7C7DED6D2B36786B` (`title`),
  KEY `IDX_7C7DED6DE0D4FDE1` (`published_at`),
  KEY `ns_node_translation_published` (`node_id`,`translation_id`,`published_at`),
  KEY `ns_title_published` (`title`,`published_at`),
  KEY `ns_node_discr_translation` (`node_id`,`discr`,`translation_id`),
  KEY `ns_node_discr_translation_published` (`node_id`,`discr`,`translation_id`,`published_at`),
  KEY `ns_translation_published` (`translation_id`,`published_at`),
  KEY `ns_discr_translation_published` (`discr`,`translation_id`,`published_at`),
  KEY `ns_title_translation_published` (`title`,`translation_id`,`published_at`),
  KEY `IDX_7C7DED6D53257A7C` (`main_user_id`),
  KEY `nsapp_number` (`number`),
  KEY `nsapp_price` (`price`),
  KEY `nsapp_layout` (`layout`),
  KEY `nsapp_sticky` (`sticky`),
  KEY `nsapp_stickytest` (`stickytest`),
  KEY `nsapp_unpublished_at` (`unpublished_at`),
  KEY `ns_no_index` (`no_index`),
  KEY `nsapp_realm_a_secret` (`realm_a_secret`),
  CONSTRAINT `FK_7C7DED6D460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_7C7DED6D53257A7C` FOREIGN KEY (`main_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `FK_7C7DED6D9CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes_sources_documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ns_id` int NOT NULL,
  `document_id` int NOT NULL,
  `position` double NOT NULL,
  `field_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `image_crop_alignment` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hotspot` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_1CD104F7AA2D61` (`ns_id`),
  KEY `IDX_1CD104F7C33F7837` (`document_id`),
  KEY `IDX_1CD104F7462CE4F5` (`position`),
  KEY `nsdoc_field` (`ns_id`,`field_name`),
  KEY `nsdoc_field_position` (`ns_id`,`field_name`,`position`),
  CONSTRAINT `FK_1CD104F7AA2D61` FOREIGN KEY (`ns_id`) REFERENCES `nodes_sources` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_1CD104F7C33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes_tags` (
  `node_id` int NOT NULL,
  `tag_id` int NOT NULL,
  `position` double NOT NULL DEFAULT '1',
  `id` binary(16) NOT NULL COMMENT '(DC2Type:uuid)',
  PRIMARY KEY (`id`),
  KEY `nodes_tags_node_id` (`node_id`),
  KEY `nodes_tags_tag_id` (`tag_id`),
  KEY `nodes_tags_node_id_position` (`node_id`,`position`),
  KEY `nodes_tags_tag_id_position` (`tag_id`,`position`),
  KEY `nodes_tags_position` (`position`),
  CONSTRAINT `FK_5B5CB38C460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_5B5CB38CBAD26311` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `nodes_to_nodes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_a_id` int NOT NULL,
  `node_b_id` int NOT NULL,
  `position` double NOT NULL,
  `field_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_761F9A91FC7ADECE` (`node_a_id`),
  KEY `IDX_761F9A91EECF7120` (`node_b_id`),
  KEY `IDX_761F9A91462CE4F5` (`position`),
  KEY `node_a_field` (`node_a_id`,`field_name`),
  KEY `node_a_field_position` (`node_a_id`,`field_name`,`position`),
  KEY `node_b_field` (`node_b_id`,`field_name`),
  KEY `node_b_field_position` (`node_b_id`,`field_name`,`position`),
  CONSTRAINT `FK_761F9A91EECF7120` FOREIGN KEY (`node_b_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_761F9A91FC7ADECE` FOREIGN KEY (`node_a_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `page_folder_references` (
  `page_id` int NOT NULL,
  `folder_references_id` int NOT NULL,
  PRIMARY KEY (`page_id`,`folder_references_id`),
  KEY `IDX_FB5494AAC4663E4` (`page_id`),
  KEY `IDX_FB5494AAAC7ADADE` (`folder_references_id`),
  CONSTRAINT `FK_FB5494AAAC7ADADE` FOREIGN KEY (`folder_references_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_FB5494AAC4663E4` FOREIGN KEY (`page_id`) REFERENCES `nodes_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `positioned_page_user` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_source_id` int DEFAULT NULL,
  `user_id` int DEFAULT NULL,
  `position` double NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_3C43EBC78E831402` (`node_source_id`),
  KEY `IDX_3C43EBC7A76ED395` (`user_id`),
  KEY `ppu_position` (`position`),
  KEY `ppu_node_source_id_position` (`node_source_id`,`position`),
  CONSTRAINT `FK_3C43EBC78E831402` FOREIGN KEY (`node_source_id`) REFERENCES `nodes_sources` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_3C43EBC7A76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `realms` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `plain_password` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `serialization_group` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `behaviour` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `role` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_7DF2621A5E237E06` (`name`),
  KEY `realms_type` (`type`),
  KEY `realms_behaviour` (`behaviour`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `realms_nodes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_id` int NOT NULL,
  `realm_id` int NOT NULL,
  `inheritance_type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `realms_nodes_unique` (`node_id`,`realm_id`),
  KEY `realms_nodes_inheritance_type` (`inheritance_type`),
  KEY `realms_nodes_realm` (`realm_id`),
  KEY `realms_nodes_node` (`node_id`),
  KEY `realms_nodes_node_inheritance_type` (`node_id`,`inheritance_type`),
  CONSTRAINT `FK_A6FCC99F460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_A6FCC99F9DFF5F89` FOREIGN KEY (`realm_id`) REFERENCES `realms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `realms_users` (
  `realm_id` int NOT NULL,
  `user_id` int NOT NULL,
  PRIMARY KEY (`realm_id`,`user_id`),
  KEY `IDX_AF42698A9DFF5F89` (`realm_id`),
  KEY `IDX_AF42698AA76ED395` (`user_id`),
  CONSTRAINT `FK_AF42698A9DFF5F89` FOREIGN KEY (`realm_id`) REFERENCES `realms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_AF42698AA76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `redirections` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ns_id` int DEFAULT NULL,
  `query` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `redirectUri` text COLLATE utf8mb4_unicode_ci,
  `type` smallint NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `use_count` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_38F5ECE424BDB5EB` (`query`),
  KEY `IDX_38F5ECE4AA2D61` (`ns_id`),
  KEY `redirection_use_count` (`use_count`),
  KEY `redirection_created_at` (`created_at`),
  KEY `redirection_updated_at` (`updated_at`),
  CONSTRAINT `FK_38F5ECE4AA2D61` FOREIGN KEY (`ns_id`) REFERENCES `nodes_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `settings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `setting_group_id` int DEFAULT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  `value` longtext COLLATE utf8mb4_unicode_ci,
  `visible` tinyint(1) NOT NULL DEFAULT '1',
  `type` smallint NOT NULL DEFAULT '0',
  `defaultValues` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_E545A0C55E237E06` (`name`),
  KEY `IDX_E545A0C550DDE1BD` (`setting_group_id`),
  KEY `IDX_E545A0C58CDE5729` (`type`),
  KEY `IDX_E545A0C55E237E06` (`name`),
  KEY `IDX_E545A0C57AB0E859` (`visible`),
  CONSTRAINT `FK_E545A0C550DDE1BD` FOREIGN KEY (`setting_group_id`) REFERENCES `settings_groups` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `settings_groups` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `in_menu` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_FFD519025E237E06` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `stack_types` (
  `node_id` int NOT NULL,
  `nodetype_name` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`node_id`,`nodetype_name`),
  KEY `IDX_DE24E53460D9FD7` (`node_id`),
  CONSTRAINT `FK_DE24E53460D9FD7` FOREIGN KEY (`node_id`) REFERENCES `nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `tags` (
  `id` int NOT NULL AUTO_INCREMENT,
  `parent_tag_id` int DEFAULT NULL,
  `color` varchar(7) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#000000',
  `tag_name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `visible` tinyint(1) NOT NULL DEFAULT '1',
  `children_order` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'position',
  `children_order_direction` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ASC',
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  `position` double NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_6FBC9426B02CC1B0` (`tag_name`),
  KEY `IDX_6FBC9426F5C1A0D7` (`parent_tag_id`),
  KEY `IDX_6FBC94267AB0E859` (`visible`),
  KEY `IDX_6FBC9426EAD2C891` (`locked`),
  KEY `IDX_6FBC9426462CE4F5` (`position`),
  KEY `IDX_6FBC94268B8E8428` (`created_at`),
  KEY `IDX_6FBC942643625D9F` (`updated_at`),
  KEY `tag_parent_visible` (`parent_tag_id`,`visible`),
  KEY `tag_parent_position` (`parent_tag_id`,`position`),
  KEY `tag_visible_position` (`visible`,`position`),
  KEY `tag_parent_visible_position` (`parent_tag_id`,`visible`,`position`),
  CONSTRAINT `FK_6FBC9426F5C1A0D7` FOREIGN KEY (`parent_tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `tags_translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `tag_id` int NOT NULL,
  `translation_id` int NOT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_95D326DCBAD263119CAA2B25` (`tag_id`,`translation_id`),
  KEY `IDX_95D326DCBAD26311` (`tag_id`),
  KEY `IDX_95D326DC9CAA2B25` (`translation_id`),
  CONSTRAINT `FK_95D326DC9CAA2B25` FOREIGN KEY (`translation_id`) REFERENCES `translations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_95D326DCBAD26311` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `tags_translations_documents` (
  `id` int NOT NULL AUTO_INCREMENT,
  `tag_translation_id` int NOT NULL,
  `document_id` int NOT NULL,
  `position` double NOT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_6E886F1F22010F1` (`tag_translation_id`),
  KEY `IDX_6E886F1FC33F7837` (`document_id`),
  KEY `IDX_6E886F1F462CE4F5` (`position`),
  KEY `tagtranslation_position` (`tag_translation_id`,`position`),
  CONSTRAINT `FK_6E886F1F22010F1` FOREIGN KEY (`tag_translation_id`) REFERENCES `tags_translations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `FK_6E886F1FC33F7837` FOREIGN KEY (`document_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `translations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `override_locale` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `default_translation` tinyint(1) NOT NULL DEFAULT '0',
  `available` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_C6B7DA874180C698` (`locale`),
  UNIQUE KEY `UNIQ_C6B7DA875E237E06` (`name`),
  UNIQUE KEY `UNIQ_C6B7DA873F824FD6` (`override_locale`),
  KEY `IDX_C6B7DA87A58FA485` (`available`),
  KEY `IDX_C6B7DA87609A56D9` (`default_translation`),
  KEY `IDX_C6B7DA878B8E8428` (`created_at`),
  KEY `IDX_C6B7DA8743625D9F` (`updated_at`),
  KEY `IDX_C6B7DA87A58FA485609A56D9` (`available`,`default_translation`),
  KEY `IDX_C6B7DA87A58FA4854180C698` (`available`,`locale`),
  KEY `IDX_C6B7DA87A58FA4853F824FD6` (`available`,`override_locale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `two_factor_users` (
  `user_id` int NOT NULL,
  `secret` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `backup_codes` json DEFAULT NULL,
  `trusted_version` int NOT NULL DEFAULT '1',
  `algorithm` varchar(6) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `period` smallint DEFAULT NULL,
  `digits` smallint DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `UNIQ_12ED8E9FA76ED395` (`user_id`),
  CONSTRAINT `FK_12ED8E9FA76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `url_aliases` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ns_id` int NOT NULL,
  `alias` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_E261ED65E16C6B94` (`alias`),
  KEY `IDX_E261ED65AA2D61` (`ns_id`),
  CONSTRAINT `FK_E261ED65AA2D61` FOREIGN KEY (`ns_id`) REFERENCES `nodes_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_log_entries` (
  `id` int NOT NULL AUTO_INCREMENT,
  `action` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `logged_at` datetime NOT NULL,
  `object_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `object_class` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `version` int NOT NULL,
  `data` longtext COLLATE utf8mb4_unicode_ci COMMENT '(DC2Type:array)',
  `username` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `log_class_lookup_idx` (`object_class`),
  KEY `log_date_lookup_idx` (`logged_at`),
  KEY `log_user_lookup_idx` (`username`),
  KEY `log_version_lookup_idx` (`object_id`,`object_class`,`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
CREATE TABLE `user_metadata` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int DEFAULT NULL,
  `metadata` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_AF99D014A76ED395` (`user_id`),
  CONSTRAINT `FK_AF99D014A76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_validation_tokens` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int DEFAULT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_valid_until` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_D613F87E5F37A13B` (`token`),
  KEY `IDX_D613F87EA76ED395` (`user_id`),
  CONSTRAINT `FK_D613F87EA76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `usergroups` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(250) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_roles` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_98972EB45E237E06` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `users` (
  `id` int NOT NULL AUTO_INCREMENT,
  `chroot_id` int DEFAULT NULL,
  `picture_url` longtext COLLATE utf8mb4_unicode_ci,
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `confirmation_token` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `password_requested_at` datetime DEFAULT NULL,
  `username` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_login` datetime DEFAULT NULL,
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  `credentials_expires_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `locale` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `firstName` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lastName` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `company` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `publicName` varchar(250) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_roles` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UNIQ_1483A5E9F85E0677` (`username`),
  UNIQUE KEY `UNIQ_1483A5E9E7927C74` (`email`),
  UNIQUE KEY `UNIQ_1483A5E9C05FB297` (`confirmation_token`),
  KEY `IDX_1483A5E96483A539` (`chroot_id`),
  KEY `idx_users_enabled` (`enabled`),
  KEY `idx_users_expires_at` (`expires_at`),
  KEY `idx_users_locale` (`locale`),
  KEY `idx_users_username` (`username`),
  KEY `idx_users_email` (`email`),
  KEY `idx_users_credentials_expires_at` (`credentials_expires_at`),
  KEY `idx_users_password_requested_at` (`password_requested_at`),
  KEY `idx_users_last_login` (`last_login`),
  KEY `idx_users_locked` (`locked`),
  KEY `idx_user_created_at` (`created_at`),
  KEY `idx_user_updated_at` (`updated_at`),
  CONSTRAINT `FK_1483A5E96483A539` FOREIGN KEY (`chroot_id`) REFERENCES `nodes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `users_groups` (
  `user_id` int NOT NULL,
  `group_id` int NOT NULL,
  PRIMARY KEY (`user_id`,`group_id`),
  KEY `IDX_FF8AB7E0A76ED395` (`user_id`),
  KEY `IDX_FF8AB7E0FE54D947` (`group_id`),
  CONSTRAINT `FK_FF8AB7E0A76ED395` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `FK_FF8AB7E0FE54D947` FOREIGN KEY (`group_id`) REFERENCES `usergroups` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `webhooks` (
  `message_type` varchar(255) COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  `uri` longtext COLLATE utf8mb3_unicode_ci,
  `payload` json DEFAULT NULL,
  `throttleSeconds` int NOT NULL,
  `last_triggered_at` datetime DEFAULT NULL,
  `automatic` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `root_node` int DEFAULT NULL,
  `description` longtext COLLATE utf8mb3_unicode_ci,
  `id` binary(16) NOT NULL COMMENT '(DC2Type:uuid)',
  `secret` varchar(255) COLLATE utf8mb3_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_message_type` (`message_type`),
  KEY `webhook_created_at` (`created_at`),
  KEY `webhook_updated_at` (`updated_at`),
  KEY `webhook_last_triggered_at` (`last_triggered_at`),
  KEY `webhook_automatic` (`automatic`),
  KEY `webhook_root_node` (`root_node`),
  CONSTRAINT `FK_998C4FDDC2A25172` FOREIGN KEY (`root_node`) REFERENCES `nodes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20230713224034','2026-12-21 21:46:23',125);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20230803143556','2026-12-21 21:46:23',21);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20230804140011','2026-12-21 21:46:23',13);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20240326141603','2026-12-21 21:46:23',14);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20250519140947','2026-12-21 21:46:24',13);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20250519152532','2026-12-21 21:46:24',12);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20250526181136','2026-12-21 21:46:24',12);
INSERT INTO `doctrine_migration_versions` VALUES ('DoctrineMigrations\\Version20261216104713','2026-12-21 21:46:24',11);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20201203004857','2026-12-21 21:46:21',461);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20201214232628','2026-12-21 21:46:22',92);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20201225181256','2026-12-21 21:46:22',0);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210423072744','2026-12-21 21:46:22',9);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210423161606','2026-12-21 21:46:22',61);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210423164248','2026-12-21 21:46:22',108);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210506085247','2026-12-21 21:46:22',98);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210520092543','2026-12-21 21:46:22',22);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210527131435','2026-12-21 21:46:22',8);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210701151713','2026-12-21 21:46:22',2);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210715120118','2026-12-21 21:46:22',13);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20210802132310','2026-12-21 21:46:22',4);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220104132107','2026-12-21 21:46:22',7);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220204180955','2026-12-21 21:46:22',66);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220525131842','2026-12-21 21:46:22',26);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220525150545','2026-12-21 21:46:22',6);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220530112008','2026-12-21 21:46:22',2);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220530132117','2026-12-21 21:46:22',8);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220602173719','2026-12-21 21:46:22',38);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220622141902','2026-12-21 21:46:22',5);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220623133037','2026-12-21 21:46:22',11);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220729100037','2026-12-21 21:46:22',10);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20220901082425','2026-12-21 21:46:22',26);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20221007085729','2026-12-21 21:46:22',11);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20221018195433','2026-12-21 21:46:22',16);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20221220181250','2026-12-21 21:46:22',10);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230125105107','2026-12-21 21:46:22',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230607134403','2026-12-21 21:46:22',196);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230615122615','2026-12-21 21:46:23',5);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230628143106','2026-12-21 21:46:23',29);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230628170203','2026-12-21 21:46:23',11);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230712163432','2026-12-21 21:46:23',8);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230712171650','2026-12-21 21:46:23',2);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230803131631','2026-12-21 21:46:23',137);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230804153629','2026-12-21 21:46:23',14);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230828092821','2026-12-21 21:46:23',56);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230829082257','2026-12-21 21:46:23',6);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230905140844','2026-12-21 21:46:23',32);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20230915134833','2026-12-21 21:46:23',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20231012154717','2026-12-21 21:46:23',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20231013132932','2026-12-21 21:46:23',24);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240214143213','2026-12-21 21:46:23',17);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240214143849','2026-12-21 21:46:23',18);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240214145403','2026-12-21 21:46:23',3);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305124809','2026-12-21 21:46:23',3);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305125653','2026-12-21 21:46:23',4);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305132609','2026-12-21 21:46:23',4);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305133122','2026-12-21 21:46:23',3);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305133641','2026-12-21 21:46:23',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305134734','2026-12-21 21:46:23',13);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305142243','2026-12-21 21:46:23',70);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240305143443','2026-12-21 21:46:23',17);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240318184555','2026-12-21 21:46:23',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240318184556','2026-12-21 21:46:23',66);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240318204224','2026-12-21 21:46:23',27);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240603210209','2026-12-21 21:46:23',10);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240604143759','2026-12-21 21:46:23',14);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240702205419','2026-12-21 21:46:23',5);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20240713204610','2026-12-21 21:46:23',10);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20241204010215','2026-12-21 21:46:24',66);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20241218095458','2026-12-21 21:46:24',5);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250124133946','2026-12-21 21:46:24',87);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250205133753','2026-12-21 21:46:24',49);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250210133022','2026-12-21 21:46:24',72);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250213093448','2026-12-21 21:46:24',1);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250218125729','2026-12-21 21:46:24',1);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250220122840','2026-12-21 21:46:24',12);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250226144713','2026-12-21 21:46:24',17);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250306094643','2026-12-21 21:46:24',16);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250321141545','2026-12-21 21:46:24',4);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250325092319','2026-12-21 21:46:24',16);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250603212716','2026-12-21 21:46:24',25);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250603212926','2026-12-21 21:46:24',17);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250603213739','2026-12-21 21:46:24',19);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250701103317','2026-12-21 21:46:24',27);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250701113948','2026-12-21 21:46:24',1);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250701120236','2026-12-21 21:46:24',26);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250923153257','2026-12-21 21:46:24',32);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20250923153525','2026-12-21 21:46:24',34);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20251118100600','2026-12-21 21:46:24',38);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\Migrations\\Version20260817110349','2026-12-21 21:46:24',3);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\TwoFactorBundle\\Migrations\\Version20230413154052','2026-12-21 21:46:22',6);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\TwoFactorBundle\\Migrations\\Version20230413210155','2026-12-21 21:46:22',3);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\UserBundle\\Migrations\\Version20220613144815','2026-12-21 21:46:22',5);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\UserBundle\\Migrations\\Version20220615142220','2026-12-21 21:46:22',8);
INSERT INTO `doctrine_migration_versions` VALUES ('RZ\\Roadiz\\UserBundle\\Migrations\\Version20220718100618','2026-12-21 21:46:22',5);
