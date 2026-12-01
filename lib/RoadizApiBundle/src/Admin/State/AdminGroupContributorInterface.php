<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

/**
 * One group of a grouped response (usage, search), paged by AdminGroupPager.
 */
interface AdminGroupContributorInterface
{
    /**
     * Group key, unique among the groups of a response (`?group=` value).
     */
    public function getKey(): string;

    public function getLabel(): string;
}
