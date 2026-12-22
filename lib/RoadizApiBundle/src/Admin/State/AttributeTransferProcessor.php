<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttribute;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeImport;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Attribute import and export, in the JSON format of the back-office (AttributeManager):
 *
 * - `GET /api/admin/attributes/export`: every attribute with its group and translations, as an attachment;
 * - `POST /api/admin/attributes/import` `{attributes}`: creates or updates every attribute and group of the entries,
 *   all or none (an invalid entry is a 422, nothing saved), 200 with the imported attributes. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminAttributeImport|null, AdminAttributeImport|JsonResponse>
 *
 * @internal
 */
final readonly class AttributeTransferProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AttributeManager $attributeManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminAttributeImport|JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        if (!$data instanceof AdminAttributeImport) {
            return new JsonResponse($this->attributeManager->export($actor), 200, [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('attributes_%s.json', date('YmdHi'))),
            ], true);
        }
        $json = json_encode($data->attributes, \JSON_THROW_ON_ERROR);

        return AdminDryRun::run(
            $context,
            fn () => $this->attributeManager->checkImport($actor, $json),
            fn () => new AdminAttributeImport(array_map(
                fn (Attribute $attribute) => AdminAttribute::fromEntity($attribute),
                $this->attributeManager->import($actor, $json),
            )),
        );
    }
}
