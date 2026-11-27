<?php

declare(strict_types=1);

namespace MageSuite\ProductBestsellersRanking\Test\Integration\Model;

class StaleScoresTest extends AbstractCalculationsTestCase
{
    protected ?\Magento\Framework\ObjectManagerInterface $objectManager;
    protected ?\MageSuite\ProductBestsellersRanking\Model\ScoreCalculation $scoreCalculationModel;
    protected ?\MageSuite\ProductBestsellersRanking\DataProviders\BoostingFactorDataProvider $boostingFactorDataProvider;
    protected ?\Magento\Catalog\Api\ProductRepositoryInterface $productRepository;
    protected ?\Magento\Framework\App\ResourceConnection $resourceConnection;
    protected ?\Magento\Eav\Model\Config $eavConfig;
    protected ?\Magento\Framework\EntityManager\MetadataPool $metadataPool;
    protected ?\Magento\Store\Model\StoreManagerInterface $storeManager;

    public function setUp(): void
    {
        $this->objectManager = \Magento\TestFramework\Helper\Bootstrap::getObjectManager();

        $this->scoreCalculationModel = $this->objectManager->get(\MageSuite\ProductBestsellersRanking\Model\ScoreCalculation::class);
        $this->boostingFactorDataProvider = $this->objectManager->get(\MageSuite\ProductBestsellersRanking\DataProviders\BoostingFactorDataProvider::class);
        $this->productRepository = $this->objectManager->get(\Magento\Catalog\Api\ProductRepositoryInterface::class);
        $this->resourceConnection = $this->objectManager->get(\Magento\Framework\App\ResourceConnection::class);
        $this->eavConfig = $this->objectManager->get(\Magento\Eav\Model\Config::class);
        $this->metadataPool = $this->objectManager->get(\Magento\Framework\EntityManager\MetadataPool::class);
        $this->storeManager = $this->objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);
    }

    #[\Magento\TestFramework\Fixture\AppIsolation(true)]
    #[\Magento\TestFramework\Fixture\DbIsolation(true)]
    #[\Magento\TestFramework\Fixture\DataFixture('MageSuite_ProductBestsellersRanking::Test/_files/product_add.php')]
    #[\Magento\TestFramework\Fixture\DataFixture('MageSuite_ProductBestsellersRanking::Test/_files/order.php')]
    public function testItResetsScoresOfProductsWithoutOrdersInPeriodToDefaultValue(): void
    {
        $productWithoutOrders = $this->productRepository->get('simple-2000000', false, 0, true);
        $productWithoutOrders->setBestsellerScoreByAmount(1000);
        $productWithoutOrders->setBestsellerScoreByTurnover(2000);
        $productWithoutOrders->setBestsellerScoreBySale(3000);
        $this->productRepository->save($productWithoutOrders);

        $storeId = (int)$this->storeManager->getStore('default')->getId();
        $this->saveStoreViewScoreByAmount($productWithoutOrders, $storeId, 4000);

        $this->boostingFactorDataProvider->setBoostingFactors($this->getBoostingFactorArray());
        $this->scoreCalculationModel->recalculateScore();

        $productWithoutOrders = $this->productRepository->get('simple-2000000', false, 0, true);
        $this->assertEquals(1, $productWithoutOrders->getBestsellerScoreByAmount());
        $this->assertEquals(1, $productWithoutOrders->getBestsellerScoreByTurnover());
        $this->assertEquals(1, $productWithoutOrders->getBestsellerScoreBySale());
        $this->assertEquals(100, $productWithoutOrders->getBestsellerScoreMultiplier());

        $storeViewProduct = $this->productRepository->get('simple-2000000', false, $storeId, true);
        $this->assertEquals(4000, $storeViewProduct->getBestsellerScoreByAmount());

        $productWithOrders = $this->productRepository->get('simple-100000', false, 0, true);
        $this->assertEquals(6001, $productWithOrders->getBestsellerScoreByAmount());
        $this->assertEquals(6000001, $productWithOrders->getBestsellerScoreByTurnover());
        $this->assertEquals(301, $productWithOrders->getBestsellerScoreBySale());
    }

    protected function saveStoreViewScoreByAmount(\Magento\Catalog\Api\Data\ProductInterface $product, int $storeId, int $value): void
    {
        $attribute = $this->eavConfig->getAttribute(\Magento\Catalog\Model\Product::ENTITY, 'bestseller_score_by_amount');
        $linkField = $this->metadataPool->getMetadata(\Magento\Catalog\Api\Data\ProductInterface::class)->getLinkField();

        $this->resourceConnection->getConnection()->insert(
            $attribute->getBackendTable(),
            [
                $linkField => $product->getData($linkField),
                'attribute_id' => (int)$attribute->getId(),
                'store_id' => $storeId,
                'value' => $value
            ]
        );
    }
}
