<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview\Exception;

/**
 * The node-source has no public URL (its node-type is not reachable), or no router generates one for the object: nothing
 * to preview.
 */
final class NodeSourceNotReachableException extends \RuntimeException
{
}
