<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminLog;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsage;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsageCounts;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminVersion;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageCountsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionRevertProcessor;
use RZ\Roadiz\CoreBundle\Entity;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The usage, usage counts, logs and versions operations of the core resources, generated from their `roadiz_api.behaviors`
 * declarations, are those written by hand before (snapshot: name, path, security, provider, version processor and subject).
 */
final class AdminHistoryBehaviorsTest extends KernelTestCase
{
    private const string DOCUMENT = "is_granted('READ', object) and (not object.isPrivate() or is_granted('READ_PRIVATE', object)) and not object.isRaw()";
    private const string ENTITY = "is_granted('READ', object.getEntity())";
    private const string BACKEND = "is_granted('ROLE_BACKEND_USER')";

    public function testGeneratedOperationsMatchTheSnapshot(): void
    {
        $usage = [AdminUsageProvider::class, AdminUsageProvider::EXTRA_PROPERTY];
        $usageCounts = [AdminUsageCountsProvider::class, AdminUsageProvider::EXTRA_PROPERTY];
        $logs = [AdminLogProvider::class, AdminLogProvider::EXTRA_PROPERTY];
        $versions = [AdminVersionProvider::class, AdminVersionProvider::EXTRA_PROPERTY, null];
        $revert = [AdminVersionProvider::class, AdminVersionProvider::EXTRA_PROPERTY, AdminVersionRevertProcessor::class];
        $documentTranslation = ['class' => Entity\DocumentTranslation::class, 'security' => "is_granted('READ', object.getDocument()) and (not object.getDocument().isPrivate() or is_granted('READ_PRIVATE', object.getDocument())) and not object.getDocument().isRaw()"];
        $nodeSource = ['class' => Entity\NodesSources::class, 'security' => "is_granted('READ', object.getNode())"];
        $tagTranslation = ['class' => Entity\TagTranslation::class, 'security' => "is_granted('READ', object.getTag())"];

        self::assertSame([
            AdminUsage::class => [
                'admin_custom_form_usage_get' => ['/admin/custom_forms/{id}/usage', self::ENTITY, $usage, ['class' => Entity\CustomForm::class]],
                'admin_document_usage_get' => ['/admin/documents/{id}/usage', self::ENTITY, $usage, ['class' => Entity\Document::class, 'security' => self::DOCUMENT]],
                'admin_node_usage_get' => ['/admin/nodes/{id}/usage', self::ENTITY, $usage, ['class' => Entity\Node::class]],
                'admin_tag_usage_get' => ['/admin/tags/{id}/usage', self::ENTITY, $usage, ['class' => Entity\Tag::class]],
            ],
            AdminUsageCounts::class => [
                'admin_custom_form_usage_counts_get' => ['/admin/custom_forms/usage_counts', self::BACKEND, $usageCounts, ['class' => Entity\CustomForm::class]],
                'admin_document_usage_counts_get' => ['/admin/documents/usage_counts', self::BACKEND, $usageCounts, ['class' => Entity\Document::class, 'security' => self::DOCUMENT]],
                'admin_node_usage_counts_get' => ['/admin/nodes/usage_counts', self::BACKEND, $usageCounts, ['class' => Entity\Node::class]],
                'admin_tag_usage_counts_get' => ['/admin/tags/usage_counts', self::BACKEND, $usageCounts, ['class' => Entity\Tag::class]],
            ],
            AdminLog::class => [
                'admin_attribute_group_logs_get_collection' => ['/admin/attribute_groups/{id}/logs', "is_granted('ROLE_ACCESS_ATTRIBUTES')", $logs, ['class' => Entity\AttributeGroup::class]],
                'admin_attribute_logs_get_collection' => ['/admin/attributes/{id}/logs', "is_granted('ROLE_ACCESS_ATTRIBUTES')", $logs, ['class' => Entity\Attribute::class]],
                'admin_custom_form_answer_logs_get_collection' => ['/admin/custom_form_answers/{id}/logs', "is_granted('ROLE_ACCESS_CUSTOMFORMS')", $logs, ['class' => Entity\CustomFormAnswer::class]],
                'admin_custom_form_field_logs_get_collection' => ['/admin/custom_form_fields/{id}/logs', "is_granted('ROLE_ACCESS_CUSTOMFORMS')", $logs, ['class' => Entity\CustomFormField::class]],
                'admin_custom_form_logs_get_collection' => ['/admin/custom_forms/{id}/logs', "is_granted('ROLE_ACCESS_CUSTOMFORMS')", $logs, ['class' => Entity\CustomForm::class]],
                'admin_document_logs_get_collection' => ['/admin/documents/{id}/logs', "is_granted('ROLE_ACCESS_DOCUMENTS')", $logs, ['class' => Entity\Document::class, 'security' => self::DOCUMENT]],
                'admin_folder_logs_get_collection' => ['/admin/folders/{id}/logs', "is_granted('ROLE_ACCESS_DOCUMENTS')", $logs, ['class' => Entity\Folder::class]],
                'admin_group_logs_get_collection' => ['/admin/groups/{id}/logs', "is_granted('ROLE_ACCESS_GROUPS')", $logs, ['class' => Entity\Group::class, 'security' => "is_granted('GROUP_READ', object)"]],
                'admin_logs_get_collection' => ['/admin/logs', "is_granted('ROLE_ACCESS_LOGS')", [AdminLogProvider::class, AdminLogProvider::EXTRA_PROPERTY], null],
                'admin_logs_not_exposed' => ['/admin/logs/{id}', null, [null, AdminLogProvider::EXTRA_PROPERTY], null],
                'admin_node_logs_get_collection' => ['/admin/nodes/{id}/logs', "is_granted('SEARCH')", $logs, ['class' => Entity\Node::class, 'logs_security' => "is_granted('READ_LOGS', object)"]],
                'admin_node_source_logs_get_collection' => ['/admin/node_sources/{id}/logs', self::BACKEND, $logs, [...$nodeSource, 'logs_security' => "is_granted('READ_LOGS', object.getNode())"]],
                'admin_node_type_decorator_logs_get_collection' => ['/admin/node_type_decorators/{id}/logs', "is_granted('ROLE_ACCESS_NODETYPES')", $logs, ['class' => Entity\NodeTypeDecorator::class]],
                'admin_realm_logs_get_collection' => ['/admin/realms/{id}/logs', "is_granted('ROLE_ACCESS_REALMS')", $logs, ['class' => Entity\Realm::class]],
                'admin_redirection_logs_get_collection' => ['/admin/redirections/{id}/logs', "is_granted('ROLE_ACCESS_REDIRECTIONS')", $logs, ['class' => Entity\Redirection::class]],
                'admin_setting_group_logs_get_collection' => ['/admin/setting_groups/{id}/logs', "is_granted('ROLE_ACCESS_SETTINGS')", $logs, ['class' => Entity\SettingGroup::class]],
                'admin_setting_logs_get_collection' => ['/admin/settings/{id}/logs', "is_granted('ROLE_ACCESS_SETTINGS')", $logs, ['class' => Entity\Setting::class]],
                'admin_tag_logs_get_collection' => ['/admin/tags/{id}/logs', "is_granted('ROLE_ACCESS_TAGS')", $logs, ['class' => Entity\Tag::class]],
                'admin_translation_logs_get_collection' => ['/admin/translations/{id}/logs', self::BACKEND, $logs, ['class' => Entity\Translation::class, 'security' => self::BACKEND]],
                'admin_user_logs_get_collection' => ['/admin/users/{id}/logs', self::BACKEND, $logs, ['class' => Entity\User::class, 'security' => "is_granted('USER_VIEW', object)", 'logs_security' => "is_granted('USER_VIEW_HISTORY', object)"]],
                'admin_webhook_logs_get_collection' => ['/admin/webhooks/{id}/logs', "is_granted('ROLE_ACCESS_WEBHOOKS')", $logs, ['class' => Entity\Webhook::class]],
            ],
            AdminVersion::class => [
                'admin_document_translation_version_get' => ['/admin/document_translations/{id}/versions/{version}', self::BACKEND, $versions, $documentTranslation],
                'admin_document_translation_version_revert' => ['/admin/document_translations/{id}/versions/{version}/revert', "is_granted('EDIT', object.getEntity().getDocument())", $revert, $documentTranslation],
                'admin_document_translation_versions_get_collection' => ['/admin/document_translations/{id}/versions', self::BACKEND, $versions, $documentTranslation],
                'admin_node_source_version_get' => ['/admin/node_sources/{id}/versions/{version}', self::BACKEND, $versions, $nodeSource],
                'admin_node_source_version_revert' => ['/admin/node_sources/{id}/versions/{version}/revert', "is_granted('EDIT_CONTENT', object.getEntity())", $revert, $nodeSource],
                'admin_node_source_versions_get_collection' => ['/admin/node_sources/{id}/versions', self::BACKEND, $versions, $nodeSource],
                'admin_node_version_get' => ['/admin/nodes/{id}/versions/{version}', self::BACKEND, $versions, ['class' => Entity\Node::class]],
                'admin_node_versions_get_collection' => ['/admin/nodes/{id}/versions', self::BACKEND, $versions, ['class' => Entity\Node::class]],
                'admin_tag_translation_version_get' => ['/admin/tag_translations/{id}/versions/{version}', self::BACKEND, $versions, $tagTranslation],
                'admin_tag_translation_version_revert' => ['/admin/tag_translations/{id}/versions/{version}/revert', "is_granted('EDIT', object.getEntity().getTag())", $revert, $tagTranslation],
                'admin_tag_translation_versions_get_collection' => ['/admin/tag_translations/{id}/versions', self::BACKEND, $versions, $tagTranslation],
            ],
        ], array_map($this->operations(...), [AdminUsage::class => AdminUsage::class, AdminUsageCounts::class => AdminUsageCounts::class, AdminLog::class => AdminLog::class, AdminVersion::class => AdminVersion::class]));
    }

    /**
     * @param class-string $resourceClass
     *
     * @return array<string, list<mixed>>
     */
    private function operations(string $resourceClass): array
    {
        $factory = static::getContainer()->get(ResourceMetadataCollectionFactoryInterface::class);
        \assert($factory instanceof ResourceMetadataCollectionFactoryInterface);
        $operations = [];
        foreach ($factory->create($resourceClass) as $resource) {
            foreach ($resource->getOperations() ?? [] as $name => $operation) {
                \assert($operation instanceof HttpOperation);
                $property = match ($resourceClass) {
                    AdminUsage::class, AdminUsageCounts::class => AdminUsageProvider::EXTRA_PROPERTY,
                    AdminLog::class => AdminLogProvider::EXTRA_PROPERTY,
                    default => AdminVersionProvider::EXTRA_PROPERTY,
                };
                $subject = $operation->getExtraProperties()[$property] ?? null;
                $operations[(string) $name] = [
                    $operation->getUriTemplate(),
                    $operation->getSecurity(),
                    [$operation->getProvider(), $property, ...AdminVersion::class === $resourceClass ? [$operation->getProcessor()] : []],
                    \is_array($subject) ? $subject : null,
                ];
            }
        }
        ksort($operations);

        return $operations;
    }
}
