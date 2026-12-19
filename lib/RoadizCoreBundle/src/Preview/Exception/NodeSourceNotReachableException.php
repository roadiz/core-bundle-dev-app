<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview\Exception;

/**
 * The node-source has no public URL (its node-type is not reachable): nothing to preview.
 */
final class NodeSourceNotReachableException extends \RuntimeException
{
}
