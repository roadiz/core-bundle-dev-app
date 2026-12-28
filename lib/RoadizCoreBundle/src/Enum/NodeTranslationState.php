<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Enum;

/**
 * State of a node in a language, see PageBlockResolver::getTranslationStates().
 */
enum NodeTranslationState: string
{
    case COMPLETE = 'complete';
    case PARTIAL = 'partial';
    case MISSING = 'missing';
}
