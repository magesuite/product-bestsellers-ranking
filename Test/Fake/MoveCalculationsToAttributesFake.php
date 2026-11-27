<?php

declare(strict_types=1);

namespace MageSuite\ProductBestsellersRanking\Test\Fake;

class MoveCalculationsToAttributesFake extends \MageSuite\ProductBestsellersRanking\Model\ResourceModel\MoveCalculationsToAttributes
{
    public function execute(): void
    {
        parent::execute();
        throw new \Exception("Query failed");
    }
}
