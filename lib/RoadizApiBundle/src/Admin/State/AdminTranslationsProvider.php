<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminEntityTranslations;
use RZ\Roadiz\ApiBundle\Admin\Translation\AdminTranslationsHandlerInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/admin/{resource}/{id}/translations`, and the subject of `PATCH|DELETE …/translations/{locale}`
 * (AdminTranslationsProcessor), of an entity declaring the `translations` behaviour. The operation declares the
 * extra property `roadiz_api.translations: {class: <entity class>, security: <expression>, item: <item operation>}`:
 * the subject is loaded by its id, else null (404) unless `security` (default `is_granted('READ', object)`) grants
 * it (see AdminSubject); a `{locale}` unknown to the site is a 404.
 *
 * Its translations are those of the AdminTranslationsHandlerInterface supporting it, default locale first.
 *
 * @implements ProviderInterface<AdminEntityTranslations>
 */
final readonly class AdminTranslationsProvider implements ProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.translations';

    /**
     * @param iterable<AdminTranslationsHandlerInterface> $handlers
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminSubject $adminSubject,
        private TranslationRepository $translationRepository,
        #[AutowireIterator(AdminTranslationsHandlerInterface::class)]
        private iterable $handlers,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminEntityTranslations
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $subject = $this->adminSubject->find($operation, self::EXTRA_PROPERTY, $uriVariables['id'] ?? null);
        if (null === $subject) {
            return null;
        }
        if (isset($uriVariables['locale']) && null === $this->findTranslation((string) $uriVariables['locale'])) {
            throw new NotFoundHttpException('Unknown locale.');
        }
        $default = $this->translationRepository->findDefault()?->getLocale();
        $translations = $this->getHandler($subject)->getTranslations($subject);
        // Stable: the handler order is kept after the default locale.
        usort($translations, fn (array $a, array $b) => ($default !== ($a['locale'] ?? null)) <=> ($default !== ($b['locale'] ?? null)));

        return new AdminEntityTranslations($subject, $this->adminSubject->id($subject), $translations);
    }

    public function findTranslation(string $locale): ?Translation
    {
        return $this->translationRepository->findOneBy(['locale' => $locale]);
    }

    public function getHandler(object $subject): AdminTranslationsHandlerInterface
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($subject)) {
                return $handler;
            }
        }

        throw new \LogicException(\sprintf('No %s supports %s.', AdminTranslationsHandlerInterface::class, $subject::class));
    }
}
