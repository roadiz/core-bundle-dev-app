<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTranslation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTranslationInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Translation writes through TranslationManager, which votes TranslationVoter, validates, saves and logs (see
 * AdminDryRun):
 *
 * - `POST /api/admin/translations`: create, 201 with the translation;
 * - `PATCH /api/admin/translations/{id}`: a merge-patch of `name`, `locale`, `available` and `overrideLocale`, 200;
 * - `DELETE /api/admin/translations/{id}`: delete, refused for the default and the last translation, 204;
 * - `POST /api/admin/translations/{id}/make_default`: make it the only default one, 200.
 *
 * The name and the locale are trimmed, as the back-office form does; Translation slugifies the override locale, a blank
 * one being null.
 *
 * @implements ProcessorInterface<AdminTranslationInput|AdminTranslation, AdminTranslation|JsonResponse|null>
 *
 * @internal
 */
final readonly class TranslationProcessor implements ProcessorInterface
{
    public const string MAKE_DEFAULT = 'admin_translations_make_default';
    private const array FIELDS = ['name', 'locale', 'available', 'overrideLocale'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TranslationManager $translationManager,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminTranslation|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminTranslationInput) {
            $input = self::normalized(new TranslationInput($data->name, $data->locale, $data->available, $data->overrideLocale));

            return AdminDryRun::run(
                $context,
                fn () => $this->translationManager->checkCreate($actor, $input),
                fn () => AdminTranslation::fromEntity($this->translationManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminTranslation) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminTranslationInput::class, AdminTranslation::class));
        }
        $translation = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->translationManager->checkDelete($actor, $translation),
                function () use ($actor, $translation): null {
                    $this->translationManager->delete($actor, $translation);

                    return null;
                },
            );
        }
        if (self::MAKE_DEFAULT === $operation->getName()) {
            return AdminDryRun::run(
                $context,
                fn () => $this->translationManager->checkMakeDefault($actor, $translation),
                fn () => AdminTranslation::fromEntity($this->translationManager->makeDefault($actor, $translation)),
            );
        }
        $input = self::normalized($this->mergePatch->apply(
            TranslationInput::fromTranslation($translation),
            AdminMergePatch::body($context['request'] ?? null),
            self::FIELDS,
        ));

        return AdminDryRun::run(
            $context,
            fn () => $this->translationManager->checkUpdate($actor, $translation, $input),
            fn () => AdminTranslation::fromEntity($this->translationManager->update($actor, $translation, $input)),
        );
    }

    private static function normalized(TranslationInput $input): TranslationInput
    {
        $input->name = null !== $input->name ? trim($input->name) : null;
        $input->locale = null !== $input->locale ? trim($input->locale) : null;

        return $input;
    }
}
