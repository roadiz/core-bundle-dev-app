<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Serializer\Enricher;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Users referenced by NodesSources fields are public content: removes their back-office details
 * (avatar URL, groups names, API IRI) whatever the serialization groups. Fields from groups
 * added on purpose by the project (human, user_personal) are kept.
 */
final readonly class NodesSourcesUsersEnricher implements NormalizationEnricherInterface
{
    private const array HIDDEN_KEYS = ['pictureUrl' => true, 'groupNames' => true, 'locale' => true, '@id' => true];

    /**
     * @param \Closure(): NodeTypes $nodeTypes closure: NodeTypes loads node-types with the Serializer
     */
    public function __construct(
        #[AutowireServiceClosure(NodeTypes::class)]
        private \Closure $nodeTypes,
        #[Autowire(param: 'roadiz_core.expose_nodes_sources_users_data')]
        private bool $exposeUsersData,
    ) {
    }

    #[\Override]
    public function supports(object $data, ?string $format, array $context): bool
    {
        return !$this->exposeUsersData && $data instanceof NodesSources;
    }

    /**
     * @param NodesSources $data
     */
    #[\Override]
    public function enrich(array $normalized, object $data, ?string $format, array $context): array
    {
        foreach (($this->nodeTypes)()->get($data->getNodeTypeName())?->getFields() ?? [] as $field) {
            $key = $field->getVarName();
            $getter = $field->getGetterName();
            if (
                !($field->isManyToOne() || $field->isManyToMany())
                || !isset($normalized[$key])
                || !method_exists($data, $getter)
            ) {
                continue;
            }

            $value = $data->$getter();
            if ($value instanceof User) {
                // An IRI-only reference is removed altogether.
                $normalized[$key] = \is_array($normalized[$key]) ? array_diff_key($normalized[$key], self::HIDDEN_KEYS) : null;
                continue;
            }
            if (!is_iterable($value) || !\is_array($normalized[$key]) || !$this->containsUser($value)) {
                continue;
            }
            $normalized[$key] = array_values(array_map(
                fn (array $user) => array_diff_key($user, self::HIDDEN_KEYS),
                array_filter($normalized[$key], \is_array(...))
            ));
        }

        return $normalized;
    }

    private function containsUser(iterable $value): bool
    {
        foreach ($value as $item) {
            if ($item instanceof User) {
                return true;
            }
        }

        return false;
    }
}
