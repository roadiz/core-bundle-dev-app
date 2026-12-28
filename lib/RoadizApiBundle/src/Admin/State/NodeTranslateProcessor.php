<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTranslateInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\NodeTranslationInput;
use RZ\Roadiz\CoreBundle\Node\NodeTranslatorService;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `POST /api/admin/nodes/{id}/translate`: NodeTranslatorService, synchronous and uncapped as in the back-office,
 * 200 with the node. An unknown locale is a 422. See AdminDryRun: the dry run warns about a missing `from`
 * node-source replaced by the default translation one.
 *
 * @implements ProcessorInterface<AdminNodeTranslateInput, AdminNode|JsonResponse>
 *
 * @internal
 */
final readonly class NodeTranslateProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeTranslatorService $nodeTranslator,
        private TranslationRepository $translationRepository,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminNodeTranslateInput || !$previous instanceof AdminNode) {
            throw new \LogicException(\sprintf('Expected %s on a node.', AdminNodeTranslateInput::class));
        }
        $violations = new ConstraintViolationList();
        $to = $this->translation($data, 'to', $data->to, $violations);
        $from = null !== $data->from ? $this->translation($data, 'from', $data->from, $violations) : null;
        if (null === $to || $violations->count() > 0) {
            throw new ValidationException($violations);
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();
        $input = new NodeTranslationInput($from, $to, $data->offspring, $data->blocks);

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeTranslator->check($actor, $node, $input),
            function () use ($actor, $node, $input): AdminNode {
                $this->nodeTranslator->translate($actor, $node, $input);

                return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
            },
        );
    }

    private function translation(AdminNodeTranslateInput $data, string $property, string $locale, ConstraintViolationList $violations): ?Translation
    {
        $translation = $this->translationRepository->findOneBy(['locale' => $locale]);
        if (!$translation instanceof Translation) {
            $violations->add(new ConstraintViolation(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale), null, [], $data, $property, $locale));

            return null;
        }

        return $translation;
    }
}
