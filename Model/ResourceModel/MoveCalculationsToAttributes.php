<?php

declare(strict_types=1);

namespace MageSuite\ProductBestsellersRanking\Model\ResourceModel;

class MoveCalculationsToAttributes
{
    protected ?\Magento\Framework\DB\Adapter\AdapterInterface $connection;

    public function __construct(
        protected \Magento\Framework\App\ResourceConnection $resourceConnection,
        protected \Magento\Eav\Model\ResourceModel\Entity\Attribute $eavAttribute,
        protected \Magento\Framework\EntityManager\MetadataPool $metadataPool,
        protected \Magento\Eav\Model\Config $eavConfig
    ) {
        $this->connection = $resourceConnection->getConnection();
    }

    public function execute(): void
    {
        $bestsellersCalculationTableName = $this->resourceConnection->getTableName('bestsellers_calculations');
        $catalogProductEntityIntTableName = $this->resourceConnection->getTableName('catalog_product_entity_int');
        $catalogProductEntityTableName = $this->resourceConnection->getTableName('catalog_product_entity');
        $linkField = $this->metadataPool->getMetadata(\Magento\Catalog\Api\Data\ProductInterface::class)->getLinkField();

        foreach (\MageSuite\ProductBestsellersRanking\Model\ScoreCalculation::ATTRIBUTES as $attributeCode) {
            $attributeId = $this->eavAttribute->getIdByCode(\Magento\Catalog\Model\Product::ENTITY, $attributeCode);

            // the following cannot be implemented using native Magento query builder
            // there is no method to create insert into from select along with on duplicate key statement
            // phpcs:disable
            $this->connection->query("
               INSERT INTO
                    $catalogProductEntityIntTableName ($linkField, attribute_id, `value`, store_id)
               SELECT
                    $linkField, $attributeId, bc.$attributeCode, " . \Magento\Store\Model\Store::DEFAULT_STORE_ID . "
               FROM
                    {$bestsellersCalculationTableName} bc
               LEFT JOIN
                    {$catalogProductEntityTableName} cpe ON cpe.entity_id=bc.product_id
               ON DUPLICATE KEY
               UPDATE `value`=bc.$attributeCode
            ");
            // phpcs:enable
        }

        $this->resetScoresOfProductsWithoutCalculation($linkField);
    }

    protected function resetScoresOfProductsWithoutCalculation(string $linkField): void
    {
        $calculatedProducts = $this->connection->select()
            ->from(['bc' => $this->resourceConnection->getTableName('bestsellers_calculations')], [])
            ->join(['cpe' => $this->resourceConnection->getTableName('catalog_product_entity')], 'cpe.entity_id = bc.product_id', [$linkField]);

        foreach (\MageSuite\ProductBestsellersRanking\Model\ScoreCalculation::ATTRIBUTES as $attributeCode) {
            $attribute = $this->eavConfig->getAttribute(\Magento\Catalog\Model\Product::ENTITY, $attributeCode);

            $this->connection->update(
                $attribute->getBackendTable(),
                ['value' => $attribute->getDefaultValue()],
                [
                    'store_id = ?' => \Magento\Store\Model\Store::DEFAULT_STORE_ID,
                    'attribute_id = ?' => (int)$attribute->getId(),
                    'value <> ?' => $attribute->getDefaultValue(),
                    sprintf('%s NOT IN (?)', $linkField) => $calculatedProducts
                ]
            );
        }
    }
}
