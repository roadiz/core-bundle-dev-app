<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttribute;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Repository\AttributeGroupRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Attribute writes through AttributeManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/attributes`: create, 201 with the attribute;
 * - `PATCH /api/admin/attributes/{id}`: a merge-patch of the attribute settings (AdminMergePatch), 200 with it;
 * - `DELETE /api/admin/attributes/{id}`: delete, with its node values, 204.
 *
 * `group` and `defaultRealm` are ids (null for none), an unknown one is a 404; `documents` is the ordered list of
 * document ids (AdminDocumentReferences).
 *
 * @implements ProcessorInterface<AdminAttributeInput|AdminAttribute, AdminAttribute|JsonResponse|null>
 *
 * @internal
 */
final readonly class AttributeProcessor implements ProcessorInterface
{
    private const array FIELDS = ['code', 'type', 'color', 'searchable', 'weight'];
    private const array REFERENCES = ['group' => true, 'defaultRealm' => true, 'documents' => true];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AttributeManager $attributeManager,
        private AdminMergePatch $mergePatch,
        private AttributeGroupRepository $groupRepository,
        private RealmRepository $realmRepository,
        private AdminDocumentReferences $documentReferences,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminAttribute|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminAttributeInput) {
            $input = $this->references(new AttributeInput($data->code, null, $data->color, $data->type, $data->searchable, $data->weight), [
                'group' => $data->group,
                'defaultRealm' => $data->defaultRealm,
                'documents' => $data->documents,
            ]);

            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkCreate($actor, $input),
                fn () => AdminAttribute::fromEntity($this->attributeManager->create($actor, $input), $this->documentNormalizer),
            );
        }
        if (!$data instanceof AdminAttribute) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminAttributeInput::class, AdminAttribute::class));
        }
        $attribute = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkDelete($actor, $attribute),
                function () use ($actor, $attribute): null {
                    $this->attributeManager->delete($actor, $attribute);

                    return null;
                },
            );
        }
        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = $this->references(
            $this->mergePatch->apply(AttributeInput::fromAttribute($attribute), $patch, self::FIELDS),
            array_intersect_key($patch, self::REFERENCES),
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->attributeManager->checkUpdate($actor, $attribute, $input),
            fn () => AdminAttribute::fromEntity($this->attributeManager->update($actor, $attribute, $input), $this->documentNormalizer),
        );
    }

    /**
     * Sets the given references of the input: `group`, `defaultRealm` (id or null) and `documents` (ids).
     *
     * @param array<string, mixed> $references
     */
    private function references(AttributeInput $input, array $references): AttributeInput
    {
        if (\array_key_exists('group', $references)) {
            $id = self::id($references['group'], 'group');
            $input->group = null !== $id
                ? $this->groupRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('Attribute group %d not found.', $id)) : null;
        }
        if (\array_key_exists('defaultRealm', $references)) {
            $id = self::id($references['defaultRealm'], 'defaultRealm');
            $input->defaultRealm = null !== $id
                ? $this->realmRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('Realm %d not found.', $id)) : null;
        }
        if (\array_key_exists('documents', $references)) {
            $input->documents = $this->documentReferences->list($references['documents'], $input->documents);
        }

        return $input;
    }

    private static function id(mixed $id, string $field): ?int
    {
        return null === $id || \is_int($id) ? $id : throw new UnprocessableEntityHttpException(\sprintf('"%s" must be an id or null.', $field));
    }
}
