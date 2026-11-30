<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Serializer\Normalizer;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Users referenced by NodesSources fields are public content: removes their back-office details
 * (avatar URL, groups names, locale, API IRI) whatever the serialization groups. Fields from groups
 * added on purpose by the project (human, user_personal) are kept.
 */
final class NodesSourcesUsersNormalizer extends AbstractPathNormalizer
{
    private const HIDDEN_KEYS = ['pictureUrl' => true, 'groupNames' => true, 'locale' => true, '@id' => true];

    /**
     * @param \Closure(): NodeTypes $nodeTypes closure: NodeTypes loads node-types with the Serializer
     */
    public function __construct(
        NormalizerInterface $decorated,
        UrlGeneratorInterface $urlGenerator,
        Stopwatch $stopwatch,
        #[AutowireServiceClosure(NodeTypes::class)]
        private readonly \Closure $nodeTypes,
        #[Autowire(param: 'roadiz_core.expose_nodes_sources_users_data')]
        private readonly bool $exposeUsersData,
    ) {
        parent::__construct($decorated, $urlGenerator, $stopwatch);
    }

    /**
     * @return array|\ArrayObject|bool|float|int|mixed|string|null
     *
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
    {
        $normalized = $this->decorated->normalize($object, $format, $context);
        if ($this->exposeUsersData || !$object instanceof NodesSources || !\is_array($normalized)) {
            return $normalized;
        }

        foreach (($this->nodeTypes)()->get($object->getNodeTypeName())?->getFields() ?? [] as $field) {
            $key = $field->getVarName();
            $getter = $field->getGetterName();
            if (
                !($field->isManyToOne() || $field->isManyToMany())
                || !isset($normalized[$key])
                || !method_exists($object, $getter)
            ) {
                continue;
            }

            $value = $object->$getter();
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
