<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use RZ\Roadiz\CoreBundle\Cache\CacheManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class CacheController extends AbstractController
{
    public function __construct(
        private readonly CacheManager $cacheManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/rz-admin/cache/delete-doctrine-cache',
        name: 'deleteDoctrineCache',
        methods: ['GET', 'POST'],
    )]
    public function deleteDoctrineCache(Request $request): Response
    {
        $this->cacheManager->check($this->getActor());

        $form = $this->createFormBuilder()->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // CacheManager logs the purge and its errors: only flash them here.
            $event = $this->cacheManager->clear($this->getActor());
            $this->addFlash('confirm', $this->translator->trans('cache.deleted'));
            foreach ($event->getErrors() as $message) {
                $this->addFlash('error', sprintf('Could not clear cache: %s', $message['description']));
            }

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute('adminHomePage');
        }

        return $this->render('@RoadizRozier/cache/deleteDoctrine.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route(
        path: '/rz-admin/cache/delete-assets-cache',
        name: 'deleteAssetsCache',
        methods: ['GET', 'POST'],
    )]
    public function deleteAssetsCache(Request $request): Response
    {
        $this->cacheManager->check($this->getActor());

        $form = $this->createFormBuilder()->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->cacheManager->clearAssets($this->getActor());
            $this->addFlash('confirm', $this->translator->trans('cache.deleted'));

            /*
             * Force redirect to avoid resending form when refreshing page
             */
            return $this->redirectToRoute('adminHomePage');
        }

        return $this->render('@RoadizRozier/cache/deleteAssets.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
