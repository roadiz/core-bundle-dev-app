<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait as CoreFormViolationsTrait;

trigger_deprecation('roadiz/rozier-bundle', '2.8', 'Trait "%s" is deprecated, use "%s" instead.', FormViolationsTrait::class, CoreFormViolationsTrait::class);

/**
 * @deprecated since Roadiz 2.8, use \RZ\Roadiz\CoreBundle\Traits\FormViolationsTrait instead
 */
trait FormViolationsTrait // @phpstan-ignore trait.unused
{
    use CoreFormViolationsTrait;
}
