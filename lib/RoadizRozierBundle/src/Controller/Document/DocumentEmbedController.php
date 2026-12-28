<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Document;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\DocumentEmbedder;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\Documents\Exceptions\APINeedsAuthentificationException;
use RZ\Roadiz\RozierBundle\Form\DocumentEmbedType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\String\UnicodeString;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class DocumentEmbedController extends AbstractController
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    /**
     * Embed external document page.
     */
    public function embedAction(Request $request, DocumentEmbedder $documentEmbedder, Actor $actor, ?int $folderId = null): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $folder = $this->getFolder($folderId);
        if (null !== $folder) {
            $this->denyAccessUnlessGranted(FolderVoter::ATTACH, $folder);
        }

        $form = $this->createForm(DocumentEmbedType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $url = (string) ($form->getData()['embedUrl'] ?? '');
                $check = $documentEmbedder->check($actor, $url, $folder);
                if (!$check->isValid()) {
                    foreach ($check->violations as $violation) {
                        $form->addError(new FormError($this->translator->trans((string) $violation->getMessage())));
                    }
                } else {
                    foreach ($documentEmbedder->embed($actor, $url, $folder) as $document) {
                        $this->addFlash('confirm', $this->uploadedMessage($document));
                    }

                    /*
                     * Force redirect to avoid resending form when refreshing page
                     */
                    return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
                }
            } catch (ClientExceptionInterface $e) {
                $this->logger->error($e->getMessage());
                if (in_array($e->getResponse()->getStatusCode(), [401, 403, 404])) {
                    $form->addError(new FormError(
                        $this->translator->trans('document.media_not_found_or_private')
                    ));
                } else {
                    $form->addError(new FormError($this->translator->trans($e->getMessage())));
                }
            } catch (AccessDeniedException $e) {
                throw $e;
            } catch (APINeedsAuthentificationException|\RuntimeException|\InvalidArgumentException $e) {
                $form->addError(new FormError($this->translator->trans($e->getMessage())));
            }
        }

        return $this->render('@RoadizRozier/documents/embed.html.twig', [
            'form' => $form->createView(),
            'folder' => $folder,
        ]);
    }

    /**
     * Get random external document page.
     */
    public function randomAction(Request $request, DocumentEmbedder $documentEmbedder, Actor $actor, ?int $folderId = null): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');
        if (!$this->isCsrfTokenValid('document_random', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Bad CSRF token');
        }

        try {
            $document = $documentEmbedder->random($actor, $this->getFolder($folderId));
            $this->addFlash('confirm', $this->uploadedMessage($document));
        } catch (AccessDeniedException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());
            $this->addFlash('error', $this->translator->trans($e->getMessage()));
        }

        return $this->redirectToRoute('documentsHomePage', ['folderId' => $folderId]);
    }

    private function getFolder(?int $folderId): ?Folder
    {
        if (null === $folderId || $folderId <= 0) {
            return null;
        }

        return $this->managerRegistry->getRepository(Folder::class)->find($folderId)
            ?? throw $this->createNotFoundException('Folder not found');
    }

    private function uploadedMessage(Document $document): string
    {
        return $this->translator->trans('document.%name%.uploaded', [
            '%name%' => (new UnicodeString((string) $document))->truncate(50, '...')->toString(),
        ]);
    }
}
