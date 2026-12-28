<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeGroup;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeGroupInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Attribute group writes through AttributeManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/attribute_groups`: create, 201 with the group;
 * - `PATCH /api/admin/attribute_groups/{id}`: a merge-patch of `canonicalName` (AdminMergePatch), 200 with the group;
 * - `DELETE /api/admin/attribute_groups/{id}`: delete, its attributes kept without group, 204.
 *
 * @implements ProcessorInterface<AdminAttributeGroupInput|AdminAttributeGroup, AdminAttributeGroup|JsonResponse|null>
 *
 * @internal
 */
final readonly class AttributeGroupProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AttributeManager $attributeManager,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminAttributeGroup|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminAttributeGroupInput) {
            $input = new AttributeGroupInput($data->canonicalName);

            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkCreateGroup($actor, $input),
                fn () => AdminAttributeGroup::fromEntity($this->attributeManager->createGroup($actor, $input)),
            );
        }
        if (!$data instanceof AdminAttributeGroup) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminAttributeGroupInput::class, AdminAttributeGroup::class));
        }
        $group = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkDeleteGroup($actor, $group),
                function () use ($actor, $group): null {
                    $this->attributeManager->deleteGroup($actor, $group);

                    return null;
                },
            );
        }
        $input = $this->mergePatch->apply(AttributeGroupInput::fromGroup($group), AdminMergePatch::body($context['request'] ?? null), ['canonicalName']);

        return AdminDryRun::run(
            $context,
            fn () => $this->attributeManager->checkUpdateGroup($actor, $group, $input),
            fn () => AdminAttributeGroup::fromEntity($this->attributeManager->updateGroup($actor, $group, $input)),
        );
    }
}
