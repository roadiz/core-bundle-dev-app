<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Signal;

use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Definition of the signal of a view (`PUT /api/admin/views/{id}/signal`), checked by SignalManager.
 *
 * @internal
 */
final readonly class SignalInput
{
    /**
     * @param list<int> $users  targeted user ids; with no user nor group, the current user
     * @param list<int> $groups targeted group ids
     */
    public function __construct(
        #[Assert\Choice(callback: [self::class, 'frequencies'])]
        public string $frequency = 'daily',
        #[Assert\Choice(callback: [self::class, 'priorities'])]
        public string $priority = 'normal',
        #[Assert\Count(max: 500), Assert\All([new Assert\Type('int')])]
        public array $users = [],
        #[Assert\Count(max: 100), Assert\All([new Assert\Type('int')])]
        public array $groups = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public static function frequencies(): array
    {
        return array_column(SignalFrequency::cases(), 'value');
    }

    /**
     * @return list<string>
     */
    public static function priorities(): array
    {
        return array_column(InboxPriority::cases(), 'value');
    }
}
