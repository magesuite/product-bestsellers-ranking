# MageSuite_ProductBestsellersRanking

## Overview

- Module: `MageSuite_ProductBestsellersRanking`
- Namespace: `MageSuite\ProductBestsellersRanking`
- Package: `creativestyle/magesuite-product-bestsellers-ranking`
- GitLab repo: `magesuite/product-bestsellers-ranking`
- Project: reusable MageSuite module
- Depends on:
  - `Smile_ElasticsuiteCatalog` / `Smile_ElasticsuiteCore`: index datasource for the score attributes
  - `Magento_Catalog`, `Magento_Sales`: product attributes, `sales_order_item`
  - `Magento_Quote`, `Magento_Checkout`, `Magento_CatalogInventory`, `Magento_GroupedProduct`, `Magento_Indexer`: plugin targets, stock join, grouped buy request, fulltext invalidation (not declared in `module.xml` sequence)
- Admin config: MageSuite tab, section `bestsellers`
- ACL: `MageSuite_ProductBestsellersRanking::config_bestsellers`
- Config reader: `Helper/Configuration.php`

## Summary

Calculates bestseller scores for simple, configurable, grouped, bundle and downloadable products from `sales_order_item` and stores them in the product attributes `bestseller_score_by_amount`, `bestseller_score_by_turnover` and `bestseller_score_by_sale`, which are used for "Bestsellers" sorting in category listings and content constructor product carousels. Scores are weighted by order age (boosting factors per week, month, year and older), a per-product multiplier attribute, a turnover multiplier and a sold-out factor, limited to a configurable orders period, and can be reversed for descending sort. The calculation runs by cron or the `cs:bestsellers:recalculate` command, goes through the `bestsellers_calculations` table and is moved into the attributes in one transaction; a crash detector reschedules a crashed cron run. It also records `parent_product_id` on quote and order items so grouped products can be scored.

## Features

### 1. Score calculation (MGS-4638, IPET-3357)

- Why: earlier cron failures reset scores and broke product order in the shop; the calculation must be fast and a failure must not touch live scores
- Entry: `Service/ScoreManager.php` -> `Model/ScoreCalculation.php` -> `Model/ResourceModel/MoveCalculationsToAttributes.php`; cron `bestseller_score_calculation` (`Cron/ScoreCalculation.php`, `etc/crontab.xml`, schedule from config); CLI `cs:bestsellers:recalculate [--dry-run=1]` (`Console/Command/ScoreCalculation.php`, `CommandList` in `etc/di.xml`, sets area `frontend`)
- Config: `bestsellers/cron/enabled` (default `0`), `recalculation_schedule` (`0 3 * * *`), `use_transactions` (`1`); `bestsellers/orders_period/period` (`3` = 1 year; 0 all, 1 week, 2 month); `bestsellers/boosting_factors/*` (week `3`, month `2`, year `1`, general `0`, sold_out `1`, turnover_multiplier `100`); `bestsellers/sorting/direction` (`asc`); `bestsellers/performance/batch_size` (`1000`, not in the admin)
- DB: table `bestsellers_calculations` (product_id + 3 scores); EAV int attributes `bestseller_score_by_amount`, `_by_turnover`, `_by_sale` (default value 1) and `bestseller_score_multiplier` (percent, default 100), all written at store 0
- Logic:
  - product types come from the `supportedProductTypes` argument in `etc/di.xml`; products are read in batches per type
  - per product and age bucket: `1 + round(sum × period multiplier × product multiplier × sold-out factor)` for qty ordered, row total (× turnover multiplier) and distinct orders; only rows with `row_total > 0` and `created_at` in the orders period
  - simple: only items without parent item whose `parent_product_id` is empty or itself; grouped: scored by `parent_product_id`; configurable/bundle/downloadable: by the item's own `product_id`
  - `desc` direction stores `max + 1 - score`; then the scores are upserted into `catalog_product_entity_int` with `INSERT ... SELECT ... ON DUPLICATE KEY UPDATE` and products without a calculation are reset to the attribute default (MGS-5884); `catalogsearch_fulltext` is invalidated unless it runs on schedule
- Gotchas:
  - with `use_transactions` only the move step is in a transaction; `bestsellers_calculations` is emptied at the start of every run, so a dry run leaves its result there
  - "All orders" (period 0) is limited to the oldest bucket with a factor above 0: with the default general factor 0, all orders means the last 365 days
  - the sold-out factor applies when `cataloginventory_stock_item.qty` is 0; composite products usually have qty 0 there, so a factor other than 1 likely lowers every configurable, bundle and grouped score; unverified, only simple products are tested
  - scores are signed int columns: a high turnover with the turnover multiplier can exceed the int range (IPET-3357 saw 2147483647 for grouped products)
  - the reset writes the default to every store-0 row not in the calculation, including manually set or imported scores and unsupported product types; the MGS-5884 ticket describes deleting the rows instead
  - consumers: `creativestyle/magesuite-content-constructor-frontend` (`DataProviders/ProductCarouselDataProvider.php`) and `-admin` (`Plugin/RemapSortingFields.php`) map `bestsellers_amount` to `bestseller_score_by_amount`

### 2. Cron crash detector (MGS-4638)

- Entry: cron `bestseller_cron_crash_detector` every 5 minutes, `Cron/CronJobCrashDetector.php` -> `Service/CronJobCrashDetector.php`
- Config: `bestsellers/cron/cron_crash_detector_enabled`, default `1`
- Logic:
  - the calculation cron takes the lock `bestseller_score_calculation` and never releases it, so it is held until the PHP process ends
  - a `running` `cron_schedule` row of the calculation job without that lock is set back to `pending`, scheduled 5 minutes ahead
- Gotchas:
  - relies on a lock backend whose locks die with the process (default DB lock); the CLI command takes no lock

### 3. Parent product ID on quote and order items (IPET-737)

- Why: a grouped product's sales are stored on its child items; the grouped product needs its own score
- Entry: `Plugin/Controller/Cart/Add/AddParentProductIdToRequestParams.php` (after `getRequest` on `Magento\Checkout\Controller\Cart\Add`); observers `AddParentProductIdFromBuyRequestToQuoteItem` and `AddParentProductIdForGroupedProduct` on `sales_quote_add_item`; `Plugin/Quote/Model/Quote/Item/ToOrderItem/CopyParentProductIdToOrderItem.php` (after `convert`); all global (`etc/di.xml`, `etc/events.xml`), no sortOrder
- DB: `quote_item.parent_product_id`, `sales_order_item.parent_product_id` (+ indexes, incl. (`product_id`, `created_at`) and (`parent_product_id`, `created_at`) on `sales_order_item`)
- Logic:
  - the cart add request gets `parent_product_id` = posted `product` unless already sent; grouped children take `super_product_config/product_id` from the buy request
  - data patch `Setup/Patch/Data/UpdateParentIdForGroupedProduct.php` backfills old grouped order items from `product_options`
- Gotchas:
  - only the storefront add-to-cart controller sets it for non-grouped products; admin orders, REST/GraphQL, reorder keep it empty, which is fine for simple products (empty counts as standalone)

### 4. Elasticsuite index data

- Entry: `Model/Product/Indexer/Fulltext/Datasource/BestsellerScoreData.php`, `bestseller_score` datasource for `catalog_product` in `Smile\ElasticsuiteCore\Index\DataSourceResolver` (`etc/di.xml`)
- Logic:
  - for configurable, bundle and grouped products the score fields arrive as arrays (parent plus children values); the first value (the parent's own) is kept, so children's scores do not affect the parent's sort value

## Dead code

- `Repository/OrderItemsCollection.php`: no caller found (checked PHP, XML, PHTML in `vendor/creativestyle` and `app/code`)
- `etc/adminhtml/routes.xml` registers the admin front name `bestsellers_extension`, but the module has no controllers

## Known inaccuracies

- `etc/changelog.xml` ends at 1.4.0 (2022); later changes (grouped support, turnover multiplier, stale score reset) are not listed
- legacy setup scripts `Setup/InstallData.php`, `Setup/UpgradeData.php`, `Setup/UpgradeSchema.php` (versions up to 1.0.1) still create the attributes and a `sales_order_item.product_id` index next to `etc/db_schema.xml`
- `etc/db_schema_whitelist.json` lists only `sales_order_item.parent_product_id`; `quote_item.parent_product_id`, the indexes and `bestsellers_calculations` are missing
- the "Boosting Factor C" comment in `etc/adminhtml/system.xml` says 356 days; the code uses 365

## Tests

- `Test/Integration/Model/`: simple (period, multiplier, descending order, sold out), configurable, bundle and grouped scoring, transaction rollback (`Test/Fake/MoveCalculationsToAttributesFake.php`), reset of stale scores
- `Test/Integration/Observer/AddParentProductIdForGroupedProductTest.php`
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-product-bestsellers-ranking/Test/` (run as in `mgs-cli`)
- Not covered: crash detector, CLI command, Elasticsuite datasource, cart add plugin, downloadable scoring (fixtures exist)
