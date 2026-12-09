<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\CustomForm;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class CustomFormUtilsController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
        private readonly SerializerInterface $serializer,
        private readonly CustomFormManager $customFormManager,
        private readonly array $csvEncoderOptions,
    ) {
    }

    /**
     * Export all custom form's answers in a CSV file.
     */
    public function exportAction(Request $request, int $id, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
        $customForm = $this->managerRegistry->getRepository(CustomForm::class)->find($id);
        if (null === $customForm) {
            throw $this->createNotFoundException();
        }
        [$keys, $rows] = $this->customFormManager->exportAnswers($actor, $customForm);

        $response = new StreamedResponse(function () use ($rows, $keys) {
            echo $this->serializer->serialize([...$rows], 'csv', [
                ...$this->csvEncoderOptions,
                'csv_headers' => $keys,
            ]);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $customForm->getName().'.csv'
            )
        );

        $response->prepare($request);

        return $response;
    }

    /**
     * Duplicate custom form by ID.
     */
    public function duplicateAction(Request $request, int $id, Actor $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_CUSTOMFORMS');
        if (!$this->isCsrfTokenValid('custom_form_duplicate', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Bad CSRF token');
        }
        $existingCustomForm = $this->managerRegistry->getRepository(CustomForm::class)->find($id);
        if (null === $existingCustomForm) {
            throw $this->createNotFoundException();
        }
        $check = $this->customFormManager->checkDuplicate($actor, $existingCustomForm);
        $newCustomForm = $this->customFormManager->duplicate($actor, $existingCustomForm);
        // CustomFormManager logs the duplication: the messages are only shown.
        $this->addFlash('confirm', $this->translator->trans('duplicated.custom.form.%name%', [
            '%name%' => $existingCustomForm->getDisplayName(),
        ]));
        foreach ($check->warnings as $warning) {
            $this->addFlash('warning', $warning);
        }

        return $this->redirectToRoute('customFormsEditPage', ['id' => $newCustomForm->getId()]);
    }
}
