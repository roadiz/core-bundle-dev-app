<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Explorer\Provider;

use RZ\Roadiz\CoreBundle\Explorer\Provider\FoldersProvider as CoreFoldersProvider;

trigger_deprecation('roadiz/rozier-bundle', '2.8', 'Class "%s\FoldersProvider" is deprecated, use "%s" instead.', __NAMESPACE__, CoreFoldersProvider::class);

// Declares the alias of the former name.
class_exists(CoreFoldersProvider::class);

if (false) {
    /**
     * @deprecated since Roadiz 2.8, use \RZ\Roadiz\CoreBundle\Explorer\Provider\FoldersProvider instead
     */
    class FoldersProvider extends CoreFoldersProvider
    {
    }
}
