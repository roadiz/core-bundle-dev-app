<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AddressEffects;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUrlAliasInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Node\NodeSeoManager;
use RZ\Roadiz\CoreBundle\Routing\NodePathTree;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `/api/admin/nodes/{id}/sources/{locale}/url_aliases`: NodeSeoManager, which votes EDIT_BASE_CONTENT on the
 * node-source and validates the alias. `POST` adds an alias (201 with the node-source), `PATCH …/{aliasId}` changes it
 * (200 with the node-source), `DELETE …/{aliasId}` removes it (204). The alias is looked up among those of the
 * node-source (else 404). See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNodeSource|AdminUrlAliasInput, AdminNodeSource|JsonResponse|null>
 *
 * @internal
 */
final readonly class UrlAliasProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeSeoManager $nodeSeoManager,
        private AdminMergePatch $mergePatch,
        private AdminNodeNormalizer $normalizer,
        private AddressEffects $addressEffects,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNodeSource|JsonResponse|null
    {
        $previous = $context['previous_data'] ?? $data;
        $request = $context['request'] ?? null;
        if (!$previous instanceof AdminNodeSource || !$request instanceof Request) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNodeSource::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $source = $previous->getEntity();
        $node = $source->getNode();
        $aliases = [];
        foreach ($source->getUrlAliases() as $existing) {
            $aliases[(int) $existing->getId()] = $existing->getAlias();
        }
        ksort($aliases);
        // Aliases of the node-source with one replaced, added (id 0) or removed (null).
        $pathChanges = static function (int $id, ?string $alias) use ($source, $aliases): array {
            if (null === $alias) {
                unset($aliases[$id]);
            } elseif (0 === $id) {
                $aliases[] = $alias;
            } else {
                $aliases[$id] = $alias;
            }

            return ['aliases' => [NodePathTree::translationId($source) => array_values($aliases)]];
        };

        if ($data instanceof AdminUrlAliasInput) {
            return AdminDryRun::run(
                $context,
                fn () => $this->nodeSeoManager->checkAddAlias($actor, $source, $data->alias),
                function () use ($actor, $source, $node, $data, $pathChanges): AdminNodeSource {
                    $check = $this->nodeSeoManager->checkAddAlias($actor, $source, $data->alias);
                    $check->throwIfInvalid($data->alias);
                    [, $effects] = $this->addressEffects->apply(
                        $node,
                        $pathChanges(0, self::newAlias($check)),
                        fn () => $this->nodeSeoManager->addAlias($actor, $source, $data->alias),
                    );

                    return $this->normalizer->source($source, $effects);
                },
                fn (CheckResult $check) => ['addressEffects' => $this->addressEffects->preview($node, $pathChanges(0, self::newAlias($check)), false)],
            );
        }

        $id = $request->attributes->get('aliasId');
        $urlAlias = $source->getUrlAliases()->findFirst(fn (int $key, UrlAlias $urlAlias) => (string) $urlAlias->getId() === (string) $id)
            ?? throw new NotFoundHttpException('URL alias not found.');

        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->nodeSeoManager->checkRemoveAlias($actor, $urlAlias),
                function () use ($actor, $urlAlias): null {
                    $this->nodeSeoManager->removeAlias($actor, $urlAlias);

                    return null;
                },
                fn () => ['addressEffects' => $this->addressEffects->preview($node, $pathChanges((int) $urlAlias->getId(), null), false)],
            );
        }

        $alias = $this->mergePatch->apply(new AdminUrlAliasInput($urlAlias->getAlias()), AdminMergePatch::body($request), ['alias'])->alias;

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeSeoManager->checkUpdateAlias($actor, $urlAlias, $alias),
            function () use ($actor, $source, $node, $urlAlias, $alias, $pathChanges): AdminNodeSource {
                $check = $this->nodeSeoManager->checkUpdateAlias($actor, $urlAlias, $alias);
                $check->throwIfInvalid($alias);
                [, $effects] = $this->addressEffects->apply(
                    $node,
                    [] === $check->changes ? [] : $pathChanges((int) $urlAlias->getId(), self::newAlias($check)),
                    fn () => $this->nodeSeoManager->updateAlias($actor, $urlAlias, $alias),
                );

                return $this->normalizer->source($source, $effects);
            },
            fn (CheckResult $check) => ['addressEffects' => $this->addressEffects->preview(
                $node,
                [] === $check->changes ? [] : $pathChanges((int) $urlAlias->getId(), self::newAlias($check)),
                false,
            )],
        );
    }

    /**
     * The alias as it is saved (a slug).
     */
    private static function newAlias(CheckResult $check): string
    {
        return (string) (array_values($check->changes)[0]['to'] ?? '');
    }
}
