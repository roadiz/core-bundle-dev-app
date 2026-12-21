<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Attribute;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Form\AttributeImportType;
use RZ\Roadiz\CoreBundle\Form\AttributeType;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\AttributeVoter;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminWithBulkController;
use RZ\Roadiz\RozierBundle\Controller\ManagedCrudTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Attributes are created, edited and deleted by AttributeManager, which votes and validates: forms are bound to an
 * AttributeInput, never to the stored attribute.
 */
final class AttributeController extends AbstractAdminWithBulkController
{
    use ManagedCrudTrait;

    public function __construct(
        private readonly AttributeManager $attributeManager,
        FormFactoryInterface $formFactory,
        UrlGeneratorInterface $urlGenerator,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        TranslatorInterface $translator,
        LogTrail $logTrail,
        EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct($formFactory, $urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new AttributeInput();

        return $this->handleCreation(
            $request,
            $this->createForm(AttributeType::class, $input),
            $this->createEmptyItem($request),
            fn () => $this->attributeManager->checkCreate($this->getActor(), $input),
            fn () => $this->attributeManager->create($this->getActor(), $input),
        );
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $attribute = $this->findItem(Attribute::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $attribute);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($attribute);

        $input = AttributeInput::fromAttribute($attribute);

        return $this->handleEdition(
            $request,
            $this->createForm(AttributeType::class, $input),
            $attribute,
            fn () => $this->attributeManager->checkUpdate($this->getActor(), $attribute, $input),
            fn () => $this->attributeManager->update($this->getActor(), $attribute, $input),
        );
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $attribute = $this->findItem(Attribute::class, $id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $attribute);
        $this->additionalAssignation($request);
        $this->assignation['warnings'] = $this->attributeManager->checkDelete($this->getActor(), $attribute)->warnings;

        return $this->handleDeletion(
            $request,
            $attribute,
            fn () => $this->attributeManager->delete($this->getActor(), $attribute),
        );
    }

    /**
     * Bulk deletion deletes each attribute with AttributeManager, inside the transaction of the bulk action.
     */
    #[\Override]
    protected function removeItem(PersistableInterface $item): void
    {
        if (!$item instanceof Attribute) {
            throw new \InvalidArgumentException('Item should be instance of '.Attribute::class);
        }
        $this->attributeManager->delete($this->getActor(), $item);
    }

    /**
     * AttributeManager logs each removal: bulk actions only show the message.
     */
    #[\Override]
    protected function publishBulkConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        $this->addFlash('confirm', $message);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof Attribute;
    }

    #[\Override]
    protected function getBulkDeleteRouteName(): string
    {
        return 'attributesBulkDeletePage';
    }

    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        // Edition, deletion and bulk deletion share this check: vote the right of the requested action,
        // read from the controller method so that renamed routes keep the deletion attribute.
        $controller = $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_controller');
        $isDeletion = \is_string($controller)
            && (str_ends_with($controller, '::deleteAction') || str_ends_with($controller, '::bulkDeleteAction'));
        $this->denyAccessUnlessGranted($isDeletion ? AttributeVoter::DELETE : AttributeVoter::EDIT, $item);
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'attribute';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        $item = new Attribute();
        $item->setCode('new_attribute');

        return $item;
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/attributes';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_ATTRIBUTES';
    }

    #[\Override]
    protected function getRequiredDeletionRole(): string
    {
        return 'ROLE_ACCESS_ATTRIBUTES_DELETE';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Attribute::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return AttributeType::class;
    }

    #[\Override]
    protected function getDefaultOrder(Request $request): array
    {
        return [
            'weight' => 'DESC',
            'code' => 'ASC',
        ];
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'attributesHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'attributesEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof Attribute) {
            return $item->getCode();
        }
        throw new \InvalidArgumentException('Item should be instance of '.$this->getEntityClass());
    }

    public function importAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_ATTRIBUTES');

        $form = $this->createForm(AttributeImportType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile $file */
            $file = $form->get('file')->getData();

            if ($file->isValid()) {
                $json = (new Filesystem())->readFile($file->getPathname());
                $check = $this->attributeManager->checkImport($this->getActor(), $json);
                foreach ($check->violations as $violation) {
                    $form->get('file')->addError(new FormError(
                        trim($violation->getPropertyPath().' '.$violation->getMessage()),
                        $violation->getMessageTemplate(),
                        $violation->getParameters(),
                        $violation->getPlural(),
                        $violation,
                    ));
                }
                if ($check->isValid()) {
                    $this->attributeManager->import($this->getActor(), $json);
                    // AttributeManager logs each imported attribute: the message is only shown.
                    $this->addFlash('confirm', $this->translator->trans('%namespace%.imported', [
                        '%namespace%' => $this->translator->trans($this->getNamespace()),
                    ]));

                    return $this->redirectToRoute('attributesHomePage');
                }
            } else {
                $form->addError(new FormError($this->translator->trans('file.not_uploaded')));
            }
        }

        $this->assignation['form'] = $form->createView();

        return $this->render('@RoadizRozier/attributes/import.html.twig', $this->assignation);
    }

    public function exportAction(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted($this->getRequiredListingRole());
        $this->additionalAssignation($request);

        return new JsonResponse(
            $this->attributeManager->export($this->getActor()),
            Response::HTTP_OK,
            [
                'Content-Disposition' => sprintf(
                    'attachment; filename="%s_%s.json"',
                    $this->getNamespace(),
                    (new \DateTime())->format('YmdHi')
                ),
            ],
            true
        );
    }
}
