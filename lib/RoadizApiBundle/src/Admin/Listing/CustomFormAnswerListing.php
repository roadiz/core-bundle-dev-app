<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormAnswerRepository;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Answers of one custom form (required `customForm` filter, readable with CustomFormVoter::READ, else 404), latest
 * first. Answers hold personal data: ROLE_ACCESS_CUSTOMFORMS is the only right CustomFormAnswerVoter::READ of Core
 * needs, for every answer, as in the back-office list. Served by `GET /api/admin/custom_forms/{id}/answers`.
 *
 * @experimental the contract may still change
 */
final readonly class CustomFormAnswerListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminCustomFormAnswerRepository $repository,
        private CustomFormRepository $customFormRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return CustomFormAnswer::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Custom form answers';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Answers of a custom form, latest first.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('customForm', 'id', 'Custom form id.', required: true),
            new AdminListingFilter('locale', 'locale', 'Locale the answer was submitted in.'),
            new AdminListingFilter('processed', 'boolean', 'Whether the answer is marked as processed.'),
            new AdminListingFilter('submittedAt', 'dateRange', 'Submission date (bounds included).'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminCustomFormAnswerRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_CUSTOMFORMS');
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($actor, $filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof CustomFormAnswer);

        // The submission date, never a value nor an email: views list identifiers only.
        return ['id' => (int) $item->getId(), 'label' => $item->getSubmittedAt()?->format(\DateTimeInterface::ATOM) ?? (string) $item->getId()];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $customFormId = AdminQueryFilters::string($query, 'customForm') ?? throw new BadRequestHttpException('"customForm" is required.');
        $customForm = $this->customFormRepository->find(AdminQueryFilters::id($customFormId));
        if (!$customForm instanceof CustomForm || !$this->authorizationChecker->isGranted($actor, CustomFormVoter::READ, $customForm)) {
            throw new NotFoundHttpException('Custom form not found.');
        }

        $filters = [];
        if (null !== $locale = AdminQueryFilters::string($query, 'locale')) {
            $filters['locale'] = $locale;
        }
        if (null !== $processed = AdminQueryFilters::boolean($query, 'processed')) {
            $filters['processed'] = $processed;
        }
        foreach (AdminQueryFilters::map($query, 'submittedAt') as $bound => $value) {
            if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                throw new BadRequestHttpException('"submittedAt" accepts "after" and "before" dates.');
            }
            try {
                $filters[$bound] = new \DateTimeImmutable($value);
            } catch (\Exception) {
                throw new BadRequestHttpException(\sprintf('"submittedAt[%s]" must be a date.', $bound));
            }
        }

        return $this->repository->createAdminListQueryBuilder($customForm, $filters, AdminQueryFilters::order($query, AdminCustomFormAnswerRepository::ORDER_FIELDS, 'Answers'));
    }
}
