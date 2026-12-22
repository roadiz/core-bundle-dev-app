<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUrlAliasInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Node\NodeSeoManager;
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
        $item = fn (): AdminNodeSource => $this->normalizer->source($source);

        if ($data instanceof AdminUrlAliasInput) {
            return AdminDryRun::run(
                $context,
                fn () => $this->nodeSeoManager->checkAddAlias($actor, $source, $data->alias),
                function () use ($actor, $source, $data, $item): AdminNodeSource {
                    $this->nodeSeoManager->addAlias($actor, $source, $data->alias);

                    return $item();
                },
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
            );
        }

        $alias = $this->mergePatch->apply(new AdminUrlAliasInput($urlAlias->getAlias()), AdminMergePatch::body($request), ['alias'])->alias;

        return AdminDryRun::run(
            $context,
            fn () => $this->nodeSeoManager->checkUpdateAlias($actor, $urlAlias, $alias),
            function () use ($actor, $urlAlias, $alias, $item): AdminNodeSource {
                $this->nodeSeoManager->updateAlias($actor, $urlAlias, $alias);

                return $item();
            },
        );
    }
}
