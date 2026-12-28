<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Submission of the pages that create, edit and delete an entity with a Core manager, which votes, validates and logs
 * the change. Access checks, inputs, forms and manager calls stay in each action.
 *
 * @internal
 *
 * @phpstan-require-extends AbstractAdminController
 */
trait ManagedCrudTrait
{
    use FormViolationsTrait;

    /**
     * @param PersistableInterface             $emptyItem item of the page while nothing is created
     * @param \Closure(): CheckResult          $check
     * @param \Closure(): PersistableInterface $create
     */
    private function handleCreation(Request $request, FormInterface $form, PersistableInterface $emptyItem, \Closure $check, \Closure $create): Response
    {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check())) {
            $item = $create();
            $this->addConfirmFlash('%namespace%.%item%.was_created', $item);

            return $this->getPostSubmitResponse($item, true, $request);
        }

        return $this->renderFormPage('add', $form, $emptyItem);
    }

    /**
     * @param \Closure(): CheckResult $check
     * @param \Closure(): mixed       $update
     */
    private function handleEdition(Request $request, FormInterface $form, PersistableInterface $item, \Closure $check, \Closure $update): Response
    {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->addViolations($form, $check())) {
            $update();
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $item);

            return $this->getPostSubmitResponse($item, false, $request);
        }

        return $this->renderFormPage('edit', $form, $item);
    }

    /**
     * @param \Closure(): mixed $delete
     */
    private function handleDeletion(Request $request, PersistableInterface $item, \Closure $delete): Response
    {
        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $delete();
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $item);

            return $this->getPostDeleteResponse($item);
        }

        return $this->renderFormPage('delete', $form, $item);
    }

    private function renderFormPage(string $page, FormInterface $form, PersistableInterface $item): Response
    {
        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $item;

        return $this->render($this->getTemplateFolder().'/'.$page.'.html.twig', $this->assignation);
    }

    /**
     * @template T of PersistableInterface
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function findItem(string $class, int|string $id): PersistableInterface
    {
        $item = $this->getRepository()->find($id);
        if (!$item instanceof $class) {
            throw $this->createNotFoundException();
        }

        return $item;
    }

    private function addConfirmFlash(string $message, PersistableInterface $item): void
    {
        // The manager logs the change: the message is only shown.
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $this->getEntityName($item),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
