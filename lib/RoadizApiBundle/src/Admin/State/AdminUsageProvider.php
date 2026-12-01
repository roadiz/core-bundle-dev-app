<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\State\ProviderInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsage;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * `GET /api/admin/{resource}/{id}/usage` of any entity. The operation declares the extra property
 * `roadiz_api.usage: {class: <entity class>, security: <expression>}`: the subject is loaded by
 * its id and must be granted by `security` (default `is_granted('READ', object)`, `object` being
 * the entity), else null (404) before anything else is read.
 *
 * Then one group per AdminUsageContributorInterface supporting the subject, each filtered by its
 * contributor (readable items only, totals included), at most `itemsPerPage` (default 50, 1 to
 * 100) items per group: `next` links the next page of a group (`?group={key}&page=`), which
 * returns this group alone. An unknown group is a 400.
 *
 * @implements ProviderInterface<AdminUsage>
 */
final readonly class AdminUsageProvider implements ProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.usage';
    public const string DEFAULT_SECURITY = "is_granted('READ', object)";
    public const int ITEMS_PER_GROUP = 50;
    public const int MAX_ITEMS_PER_GROUP = 100;

    /**
     * @param iterable<AdminUsageContributorInterface> $contributors
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ManagerRegistry $managerRegistry,
        private ResourceAccessCheckerInterface $resourceAccessChecker,
        private UrlGeneratorInterface $urlGenerator,
        #[AutowireIterator(AdminUsageContributorInterface::class)]
        private iterable $contributors,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminUsage
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $config = $operation->getExtraProperties()[self::EXTRA_PROPERTY] ?? null;
        $class = \is_array($config) ? ($config['class'] ?? null) : null;
        $security = \is_array($config) ? ($config['security'] ?? self::DEFAULT_SECURITY) : null;
        if (!\is_string($class) || !class_exists($class) || !\is_string($security)) {
            throw new \LogicException(\sprintf('The usage operation "%s" must declare its subject: extraProperties.%s.class.', $operation->getName(), self::EXTRA_PROPERTY));
        }

        // ponytail: integer ids only; accept other identifiers when a subject needs them.
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $subject = null !== $id ? $this->managerRegistry->getRepository($class)->find($id) : null;
        if (null === $subject || !$this->resourceAccessChecker->isGranted($class, $security, ['object' => $subject])) {
            return null;
        }

        $filters = $context['filters'] ?? [];
        $group = AdminQueryFilters::string($filters, 'group');
        $limit = AdminQueryFilters::integer($filters, 'itemsPerPage', self::ITEMS_PER_GROUP, 1, self::MAX_ITEMS_PER_GROUP);
        $page = AdminQueryFilters::integer($filters, 'page', 1, 1, 999999);
        if (null === $group && isset($filters['page'])) {
            throw new BadRequestHttpException('"page" pages one group: add "group".');
        }

        $contributors = [];
        foreach ($this->contributors as $contributor) {
            if (!$contributor->supports($subject)) {
                continue;
            }
            if (isset($contributors[$contributor->getKey()])) {
                throw new \LogicException(\sprintf('Two usage contributors of %s use the "%s" key.', $class, $contributor->getKey()));
            }
            $contributors[$contributor->getKey()] = $contributor;
        }
        if (null !== $group) {
            if (!isset($contributors[$group])) {
                throw new BadRequestHttpException(\sprintf('Unknown usage group "%s": %s.', $group, implode(', ', array_keys($contributors))));
            }
            $contributors = [$group => $contributors[$group]];
        }

        $groups = [];
        foreach ($contributors as $key => $contributor) {
            [$items, $total] = $contributor->getUsage($subject, ($page - 1) * $limit, $limit);
            $groups[] = [
                'key' => $key,
                'label' => $contributor->getLabel(),
                'total' => $total,
                'items' => $items,
                'next' => $page * $limit < $total
                    ? $this->urlGenerator->generate((string) $operation->getName(), array_filter([
                        'id' => $id,
                        'group' => $key,
                        'page' => $page + 1,
                        'itemsPerPage' => isset($filters['itemsPerPage']) ? $limit : null,
                    ]))
                    : null,
            ];
        }

        return new AdminUsage($subject, $id, $groups);
    }
}
