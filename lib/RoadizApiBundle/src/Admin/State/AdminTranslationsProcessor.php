<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminEntityTranslations;
use RZ\Roadiz\ApiBundle\Admin\Translation\AdminServiceTranslationsHandlerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `PATCH /api/admin/{resource}/{id}/translations/{locale}` and `DELETE` of an entity declaring the `translations`
 * behaviour, after AdminTranslationsProvider (404 unless the entity is readable, or for an unknown locale) and the
 * operation vote (EDIT by default):
 *
 * - PATCH (`application/merge-patch+json`, a JSON object) refuses a disabled locale (422), creates the translation
 *   (201) or updates it (200) through the AdminTranslationsHandlerInterface supporting the entity (invalid values:
 *   422), and answers the item;
 * - DELETE answers 204, in a disabled locale too (clean-up), a 422 for the default locale, a 404 for a missing
 *   translation;
 * - with `?dryRun=1`, a 200 with the planned `changes` once validated, nothing written: those of the service check for an
 *   AdminServiceTranslationsHandlerInterface, else `translations/{locale}/{field}` for each translated property of the
 *   patch whose value differs (`translations/{locale}` for a deletion);
 * - otherwise flushes and logs the changes with the entity (`['entity' => $subject]`), listed in its logs, unless
 *   the handler is an AdminServiceTranslationsHandlerInterface (its service flushes and logs).
 *
 * @implements ProcessorInterface<AdminEntityTranslations, object|JsonResponse|null>
 */
final readonly class AdminTranslationsProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminTranslationsProvider $translationsProvider,
        private ManagerRegistry $managerRegistry,
        private AdminItem $adminItem,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?object
    {
        if (!$data instanceof AdminEntityTranslations) {
            throw new \LogicException(\sprintf('Expected %s.', AdminEntityTranslations::class));
        }
        $subject = $data->getEntity();
        $locale = (string) ($uriVariables['locale'] ?? '');
        $translation = $this->translationsProvider->findTranslation($locale) ?? throw new NotFoundHttpException('Unknown locale.');
        $handler = $this->translationsProvider->getHandler($subject);
        $request = $context['request'] ?? null;
        $dryRun = $request instanceof Request && '1' === $request->query->get('dryRun');
        $previous = $data->get($locale);

        if ($operation instanceof DeleteOperationInterface) {
            if ($translation->isDefaultTranslation()) {
                throw new UnprocessableEntityHttpException('The translation in the default locale cannot be deleted.');
            }
            if (null === $previous) {
                throw new NotFoundHttpException('Missing translation.');
            }
            if ($dryRun) {
                return new JsonResponse(['changes' => ['translations/'.$locale => ['from' => $previous, 'to' => null]], 'warnings' => []]);
            }
            $handler->delete($subject, $locale);
            if (!$handler instanceof AdminServiceTranslationsHandlerInterface) {
                $this->managerRegistry->getManagerForClass($subject::class)?->flush();
                $this->logger->info(\sprintf('Translation deleted: translations/%s', $locale), ['entity' => $subject]);
            }

            return null;
        }

        if (!$translation->isAvailable()) {
            throw new UnprocessableEntityHttpException(\sprintf('The locale "%s" is disabled.', $locale));
        }
        $patch = AdminMergePatch::body($request);
        if ($dryRun && $handler instanceof AdminServiceTranslationsHandlerInterface) {
            return AdminDryRun::run($context, fn () => $handler->check($subject, $locale, $patch), static fn () => throw new \LogicException('Dry run only.'));
        }
        $changes = self::changes($data, $locale, $previous, $patch);
        try {
            $created = $handler->upsert($subject, $locale, $patch, $dryRun);
        } catch (ValidationFailedException $exception) {
            throw new ValidationException($exception->getViolations());
        }
        if ($dryRun) {
            return new JsonResponse(['changes' => (object) $changes, 'warnings' => []]);
        }
        // A service-backed handler flushed and logged.
        if (!$handler instanceof AdminServiceTranslationsHandlerInterface) {
            $this->managerRegistry->getManagerForClass($subject::class)?->flush();
            if ($created || [] !== $changes) {
                $this->logger->info(
                    \sprintf('Translation %s: %s', $created ? 'created' : 'updated', implode(', ', [] !== $changes ? array_keys($changes) : ['translations/'.$locale])),
                    ['entity' => $subject]
                );
            }
        }
        if ($created) {
            $request?->attributes->set('_api_response_status', 201);
        }

        return $this->getItem($operation, $uriVariables, $context);
    }

    /**
     * Changes of a generic merge-patch: the translated properties (those of the `getTranslations()` entries, or the
     * patch keys for a created translation; `id` and `locale` excepted) whose value differs, `null` and `''` being both
     * empty.
     *
     * @param array<string, mixed>|null $previous
     * @param array<string, mixed>      $patch
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function changes(AdminEntityTranslations $data, string $locale, ?array $previous, array $patch): array
    {
        $fields = [];
        foreach ($data->translations as $translation) {
            $fields = [...$fields, ...$translation];
        }
        // A created translation, or an entity without any yet, has no known properties: report the patch keys.
        if (null === $previous || [] === $fields) {
            $fields = $patch;
        }
        unset($fields['id'], $fields['locale']);
        $changes = [];
        foreach (array_intersect_key($patch, $fields) as $field => $value) {
            $from = $previous[$field] ?? null;
            if ($from !== $value && !(\in_array($from, [null, ''], true) && \in_array($value, [null, ''], true))) {
                $changes['translations/'.$locale.'/'.$field] = ['from' => $from, 'to' => $value];
            }
        }

        return $changes;
    }

    /**
     * The entity item, as its Get operation (`roadiz_api.translations.item`) provides it.
     *
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    private function getItem(Operation $operation, array $uriVariables, array $context): object
    {
        $item = $operation->getExtraProperties()[AdminTranslationsProvider::EXTRA_PROPERTY]['item'] ?? null;
        $class = $operation->getClass();
        if (!\is_string($item) || null === $class) {
            throw new \LogicException(\sprintf('The operation "%s" declares no item operation.', $operation->getName()));
        }

        return $this->adminItem->get($class, $item, ['id' => $uriVariables['id'] ?? null], $context);
    }
}
