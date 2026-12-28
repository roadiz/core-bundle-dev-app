<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Listing\Fixtures;

use Doctrine\ORM\Query\AST\WhereClause;
use Doctrine\ORM\Query\SqlOutputWalker;

/**
 * Output walker changing the SQL of a folder query, as the Gedmo TranslationWalker does.
 */
final class VisibleFolderWalker extends SqlOutputWalker
{
    #[\Override]
    public function walkWhereClause(?WhereClause $whereClause): string
    {
        return parent::walkWhereClause($whereClause).' AND '.$this->walkIdentificationVariable('f').'.visible = 1';
    }
}
