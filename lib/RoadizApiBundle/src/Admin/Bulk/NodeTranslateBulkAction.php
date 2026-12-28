<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\NodeTranslationInput;
use RZ\Roadiz\CoreBundle\Node\NodeTranslatorService;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Translates the nodes of the `Node` listing (`translate`) through NodeTranslatorService: `parameters` are those of
 * `POST /api/admin/nodes/{id}/translate`. Each node needs NodeVoter::TRANSLATE, with everything translated with it
 * (its blocks or descendants): one refused descendant, or one without any node-source, refuses the node. Nodes already
 * translated are granted but left unchanged. More than MAX_SOURCES node-sources to create is a violation (422, dry run
 * included).
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class NodeTranslateBulkAction implements AdminBulkActionInterface
{
    /** Maximum number of node-sources created by one request, blocks and descendants included. */
    public const int MAX_SOURCES = 1000;

    public function __construct(
        private NodeTranslatorService $nodeTranslator,
        private TranslationRepository $translationRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['translate'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['input' => new NodeTranslationInput(
            isset($parameters['from']) ? $this->translation('from', $parameters['from']) : null,
            $this->translation('to', $parameters['to'] ?? null),
            self::boolean('offspring', $parameters),
            self::boolean('blocks', $parameters),
        )];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->nodeRepository->findByIds($ids),
            fn (Node $node) => $this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        try {
            $check = $this->nodeTranslator->checkMany($actor, self::nodes([$item]), self::input($parameters), self::MAX_SOURCES);
        } catch (AccessDeniedException) {
            return false;
        }

        // Too many for this node alone: check() then refuses the whole selection.
        return $check->isValid() || NodeTranslatorService::TOO_MANY === $check->violations->get(0)->getCode();
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return $this->nodeTranslator->checkMany($actor, self::nodes($items), self::input($parameters), self::MAX_SOURCES);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->nodeTranslator->translateMany($actor, self::nodes($items), self::input($parameters));
    }

    private function translation(string $name, mixed $locale): Translation
    {
        if (!\is_string($locale) || '' === $locale) {
            throw new UnprocessableEntityHttpException(\sprintf('"parameters.%s" must be a locale, see /api/admin/translations.', $name));
        }
        $translation = $this->translationRepository->findOneBy(['locale' => $locale]);

        return $translation instanceof Translation
            ? $translation
            : throw new UnprocessableEntityHttpException(\sprintf('"parameters.%s": unknown locale "%s", see /api/admin/translations.', $name, $locale));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function boolean(string $name, array $parameters): bool
    {
        $value = $parameters[$name] ?? false;

        return \is_bool($value) ? $value : throw new UnprocessableEntityHttpException(\sprintf('"parameters.%s" must be a boolean.', $name));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function input(array $parameters): NodeTranslationInput
    {
        $input = $parameters['input'] ?? null;
        \assert($input instanceof NodeTranslationInput);

        return $input;
    }

    /**
     * @param list<object> $items
     *
     * @return list<Node>
     */
    private static function nodes(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Node ? $item : throw new \LogicException('Not a node.'), $items);
    }
}
