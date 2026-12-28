<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Explorer\Provider;

use RZ\Roadiz\CoreBundle\Explorer\Provider\SettingsProvider as CoreSettingsProvider;

trigger_deprecation('roadiz/rozier-bundle', '2.8', 'Class "%s\SettingsProvider" is deprecated, use "%s" instead.', __NAMESPACE__, CoreSettingsProvider::class);

// Declares the alias of the former name.
class_exists(CoreSettingsProvider::class);

if (false) {
    /**
     * @deprecated since Roadiz 2.8, use \RZ\Roadiz\CoreBundle\Explorer\Provider\SettingsProvider instead
     */
    class SettingsProvider extends CoreSettingsProvider
    {
    }
}
