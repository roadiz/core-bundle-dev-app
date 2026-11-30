<?php

declare(strict_types=1);

namespace App\Controller;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Twig front-end controller for Page nodes, written like a classic Twig project
 * controller: it renders the routed node-source without the WebResponse transformer.
 */
#[AsController]
final class PageController extends AbstractController
{
    public function __invoke(NodesSources $nodeSource): Response
    {
        return $this->render('nodeSource/page.html.twig', [
            'nodeSource' => $nodeSource,
        ]);
    }
}
