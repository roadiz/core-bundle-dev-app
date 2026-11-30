<?php

declare(strict_types=1);

namespace Themes\Rozier\AjaxControllers;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\LeafInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Extends common back-office controller, but add a request validation
 * to secure Ajax connexions.
 */
abstract class AbstractAjaxController extends AbstractController
{
    public const AJAX_TOKEN_INTENTION = 'rozier_ajax';

    public function __construct(
        protected readonly ManagerRegistry $managerRegistry,
        protected readonly SerializerInterface $serializer,
        protected readonly TranslatorInterface $translator,
    ) {
    }

    protected static array $validMethods = [
        Request::METHOD_POST,
        Request::METHOD_GET,
    ];

    protected function getTranslation(Request $request): ?TranslationInterface
    {
        $translationId = $request->get('translationId', null);
        if (\is_numeric($translationId) && $translationId > 0) {
            $translation = $this->managerRegistry
                ->getRepository(Translation::class)
                ->find($translationId);
            if (null !== $translation) {
                return $translation;
            }
        }

        return $this->managerRegistry->getRepository(Translation::class)->findDefault();
    }

    /**
     * @return bool Return true if request is valid, else throw exception
     */
    protected function validateRequest(Request $request, string $method = 'POST', bool $requestCsrfToken = true): bool
    {
        if (empty($request->get('_action'))) {
            throw new BadRequestHttpException('Wrong action requested');
        }

        if (
            true === $requestCsrfToken
            && !$this->isCsrfTokenValid(static::AJAX_TOKEN_INTENTION, $request->get('_token'))
        ) {
            throw new BadRequestHttpException('Bad CSRF token');
        }

        if (
            in_array(\mb_strtolower($method), static::$validMethods)
            && \mb_strtolower($request->getMethod()) != \mb_strtolower($method)
        ) {
            throw new BadRequestHttpException('Bad method');
        }

        return true;
    }

    /**
     * Same guard as NodeMover: no move under the item itself or one of its descendants.
     * Visited ancestors are remembered: a cycle already stored in database must not loop forever.
     */
    protected function denyMoveUnderItself(LeafInterface $item, LeafInterface $parent): void
    {
        $visited = [];
        for ($ancestor = $parent; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            if ($ancestor === $item || isset($visited[spl_object_id($ancestor)])) {
                throw new UnprocessableEntityHttpException('An item cannot be moved under itself or one of its descendants.');
            }
            $visited[spl_object_id($ancestor)] = true;
        }
    }

    protected function sortIsh(array &$arr, array $map): array
    {
        $return = [];

        while ($element = array_shift($map)) {
            foreach ($arr as $key => $value) {
                if ($element == $value->getId()) {
                    $return[] = $value;
                    unset($arr[$key]);
                    break;
                }
            }
        }

        return $return;
    }

    protected function createSerializedResponse(array $data): JsonResponse
    {
        return new JsonResponse(
            $this->serializer->serialize(
                $data,
                'json',
                ['groups' => [
                    'document_display',
                    'explorer_thumbnail',
                    'node_type:display',
                    'model',
                ]]
            ),
            200,
            [],
            true
        );
    }
}
