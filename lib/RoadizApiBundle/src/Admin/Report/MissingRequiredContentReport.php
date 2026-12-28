<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `missing_required_content` report: node-sources of readable nodes (deleted excluded) with a
 * `required` field left empty, or a relation field holding less than `minLength` or more than
 * `maxLength` items, among the node-type fields the actor may view (NodeTypeFieldVoter::VIEW).
 *
 * Same rules as the back-office: required fields are checked as the generated node-source
 * constraints (NotBlank, IsTrue for booleans, at least one item for relations), item bounds on
 * documents, nodes, custom forms and many-to-many fields only. `children-nodes` fields are not
 * checked, as in the back-office.
 *
 * @internal
 */
final readonly class MissingRequiredContentReport implements AdminReportInterface
{
    /** Relation fields whose item count is bounded by `minLength` and `maxLength`. */
    private const array COUNTED_TYPES = [FieldType::DOCUMENTS_T, FieldType::NODES_T, FieldType::CUSTOM_FORMS_T, FieldType::MANY_TO_MANY_T];

    public function __construct(
        private NodeReportScope $scope,
        private NodeUsageScope $usageScope,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'missing_required_content';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Missing required content';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Node-sources of readable nodes (deleted excluded) with an empty required field, or a documents, nodes, '
            .'custom forms or many-to-many field holding less than minLength or more than maxLength items, among the '
            .'fields the user may view, sorted by node then node-source: `node`, `nodeSource`, `locale`, `title`, '
            .'`nodeType`, `status` and `fields` (the failing field names).';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => false, 'description' => 'Translation locale (default: every locale), see /api/admin/translations.'],
            ...NodeReportScope::PARAMETERS,
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->scope->isGranted($actor);
    }

    #[\Override]
    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        $translationId = null;
        if (null !== $locale = AdminQueryFilters::string($filters, 'locale')) {
            $translation = $this->translationRepository->findOneBy(['locale' => $locale])
                ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
            $translationId = (int) $translation->getId();
        }
        [$nodeIds, $nodeTypes] = $this->scope->resolve($actor, $filters);

        $constraints = [];
        foreach ($this->usageScope->viewableFields($actor, fn (NodeTypeField $field) => null === $nodeTypes || \in_array($field->getNodeTypeName(), $nodeTypes, true)) as $field) {
            $counted = \in_array($field->getType(), self::COUNTED_TYPES, true);
            $min = max($field->isRequired() ? 1 : 0, $counted ? (int) $field->getMinLength() : 0);
            $max = $counted && $field->getMaxLength() > 0 ? $field->getMaxLength() : null;
            if (FieldType::CHILDREN_T === $field->getType() || (0 === $min && null === $max)) {
                continue;
            }
            $constraints[$field->getNodeTypeName()]['class'] ??= $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
            $constraints[$field->getNodeTypeName()]['fields'][$field->getName()] = [
                'property' => $field->getVarName(),
                'type' => $field->getType(),
                'min' => $min,
                'max' => $max,
            ];
        }

        return $this->nodeRepository->findSourcesFailingFieldConstraints($nodeIds, $constraints, $translationId, $offset, $limit);
    }
}
