<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTranslationDiff;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeField;
use RZ\Roadiz\ApiBundle\Repository\AdminLogEntryRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/nodes/{id}/translation_diff?from=&to=`: the state of each node-type field the
 * actor may view (NodeTypeFieldVoter::VIEW) between the node-sources of two locales, values read
 * and serialized as the node item (AdminNodeNormalizer), relations compared by id. Relations
 * stored per node (nodes, custom forms) are shared by every translation: not compared. Null (404)
 * unless NodeVoter::READ is granted on the node; a missing, unknown or repeated locale is a 400, a
 * node without node-source in a locale a 404.
 *
 * @implements ProviderInterface<AdminNodeTranslationDiff>
 */
final readonly class NodeTranslationDiffProvider implements ProviderInterface
{
    private const array SHARED_TYPES = [FieldType::NODES_T, FieldType::CUSTOM_FORMS_T];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private AdminLogEntryRepository $logEntryRepository,
        private DecoratedNodeTypes $nodeTypes,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminNodeTranslationDiff
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $filters = $context['filters'] ?? [];
        $known = $this->translationRepository->getAllLocales();
        [$from, $to] = array_map(function (string $name) use ($filters, $known): string {
            $locale = AdminQueryFilters::string($filters, $name) ?? throw new BadRequestHttpException(\sprintf('"%s" (a locale) is required.', $name));

            return \in_array($locale, $known, true) ? $locale : throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        }, ['from', 'to']);
        if ($from === $to) {
            throw new BadRequestHttpException('"from" and "to" must be different locales.');
        }

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $node = null !== $id ? $this->nodeRepository->find($id) : null;
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            return null;
        }

        $sources = [];
        foreach ($this->normalizer->sources($node, true, [$from, $to]) as $source) {
            $sources[$source->locale] = $source;
        }
        $entities = [];
        foreach ($node->getNodeSources() as $entity) {
            $entities[$entity->getTranslation()->getLocale()] = $entity;
        }
        foreach ([$from, $to] as $locale) {
            if (!isset($sources[$locale], $entities[$locale])) {
                throw new NotFoundHttpException(\sprintf('The node has no node-source in "%s".', $locale));
            }
        }

        $fields = [];
        foreach ($this->nodeTypes->get($node->getNodeTypeName())?->getFields() ?? [] as $field) {
            $name = $field->getName();
            // Fields the user may not view are absent from the serialized node-sources.
            if (!$field instanceof NodeTypeField || \in_array($field->getType(), self::SHARED_TYPES, true) || !\array_key_exists($name, $sources[$from]->fields ?? [])) {
                continue;
            }
            $fromValue = self::comparable($sources[$from]->fields[$name]);
            $toValue = self::comparable($sources[$to]->fields[$name] ?? null);
            $fields[] = [
                'name' => $name,
                'type' => AdminNodeTypeField::fromField($field)->type,
                'translatable' => $field->isTranslatable(),
                'state' => match (true) {
                    self::isEmpty($fromValue) && self::isEmpty($toValue) => 'empty',
                    self::isEmpty($fromValue) => 'emptyFrom',
                    self::isEmpty($toValue) => 'emptyTo',
                    $fromValue === $toValue => 'identical',
                    default => 'different',
                },
            ];
        }

        return new AdminNodeTranslationDiff(
            $node,
            (int) $node->getId(),
            $this->side($sources[$from], $entities[$from]),
            $this->side($sources[$to], $entities[$to]),
            $fields,
        );
    }

    /**
     * @return array{locale: string, nodeSource: int, title: string|null, updatedAt: \DateTimeInterface|null}
     */
    private function side(AdminNodeSource $source, NodesSources $entity): array
    {
        return [
            'locale' => $source->locale,
            'nodeSource' => $source->id,
            'title' => $source->title,
            'updatedAt' => $this->logEntryRepository->findLatestVersionDate($entity, (string) $source->id),
        ];
    }

    /**
     * A serialized field value as compared: relations (`{id, label, accessible}`) by id, as the
     * label of a document depends on the locale; text trimmed.
     */
    private static function comparable(mixed $value): mixed
    {
        $reference = fn (mixed $item): mixed => \is_array($item) && \array_key_exists('accessible', $item) ? $item['id'] ?? null : $item;
        if (\is_string($value)) {
            return trim($value);
        }

        return \is_array($value) && array_is_list($value) ? array_map($reference, $value) : $reference($value);
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === $value || [] === $value;
    }
}
