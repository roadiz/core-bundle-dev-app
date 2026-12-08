<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Tag;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\RozierBundle\Controller\FormViolationsTrait;
use RZ\Roadiz\RozierBundle\Form\MultiTagType;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsController]
final class TagMultiCreationController extends AbstractController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/rz-admin/tags/add-multiple-child/{parentTagId}',
        name: 'tagsAddMultipleChildPage',
        requirements: ['parentTagId' => '\d+']
    )]
    public function addChildAction(
        Request $request,
        TagManager $tagManager,
        Actor $actor,
        #[MapEntity(
            expr: 'repository.find(parentTagId)',
            evictCache: true,
        )]
        Tag $parentTag,
    ): Response {
        $this->denyAccessUnlessGranted(TagVoter::CREATE, $parentTag);

        $translation = $this->managerRegistry->getRepository(Translation::class)->findDefault();

        $form = $this->createForm(MultiTagType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $names = array_values(array_unique(array_map(trim(...), explode(',', (string) $form->getData()['names']))));
            if ($this->addViolations($form, $tagManager->checkCreateMany($actor, $names, $parentTag))) {
                foreach ($tagManager->createMany($actor, $names, $parentTag) as $tag) {
                    $this->addFlash('confirm', $this->translator->trans('child.tag.%name%.created', ['%name%' => $tag->getTagName()]));
                }

                return $this->redirectToRoute('tagsTreePage', ['tagId' => $parentTag->getId()]);
            }
        }

        return $this->render('@RoadizRozier/tags/add-multiple.html.twig', [
            'tag' => $parentTag,
            'form' => $form->createView(),
            'translation' => $translation,
        ]);
    }
}
