<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Explorer\Provider;

use RZ\Roadiz\CoreBundle\Explorer\Provider\UsersProvider as CoreUsersProvider;

trigger_deprecation('roadiz/rozier-bundle', '2.8', 'Class "%s\UsersProvider" is deprecated, use "%s" instead.', __NAMESPACE__, CoreUsersProvider::class);

// Declares the alias of the former name.
class_exists(CoreUsersProvider::class);

if (false) {
    /**
     * @deprecated since Roadiz 2.8, use \RZ\Roadiz\CoreBundle\Explorer\Provider\UsersProvider instead
     */
    class UsersProvider extends CoreUsersProvider
    {
    }
}
