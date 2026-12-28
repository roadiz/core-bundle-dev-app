<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

final class CustomFormUsageController extends AbstractController
{
    public function usageAction(CustomForm $id): Response
    {
        $this->denyAccessUnlessGranted(CustomFormVoter::READ, $id);
        $customForm = $id;

        return $this->render('@RoadizRozier/custom-forms/usage.html.twig', [
            'customForm' => $customForm,
            // Only list nodes the user can read (chroot).
            'usages' => $customForm->getNodes()->filter(
                fn (NodesCustomForms $usage) => $this->isGranted(NodeVoter::READ, $usage->getNode())
            ),
        ]);
    }
}
