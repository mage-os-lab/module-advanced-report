<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\Preset;

use Magento\Framework\Phrase;
use MageOS\AdvancedReport\Api\Data\ReportRequestInterface;
use MageOS\AdvancedReport\Api\PresetQueryInterface;
use MageOS\AdvancedReport\Api\ReportRunnerInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\DataSource\DataSourcePool;
use MageOS\AdvancedReport\Model\Definition\DefinitionRegistry;
use MageOS\AdvancedReport\Model\Definition\FilterOperator;
use MageOS\AdvancedReport\Model\Query\DimensionSelection;
use MageOS\AdvancedReport\Model\Query\FilterCondition;
use MageOS\AdvancedReport\Model\Query\NoSourceAvailableException;
use MageOS\AdvancedReport\Model\Query\RawResult;
use MageOS\AdvancedReport\Model\Query\ReportRequestFactory;
use MageOS\AdvancedReport\Model\Query\ResolvedQuery;
use MageOS\AdvancedReport\Model\Security\DatasetAccess;

/**
 * "Low stock with coverage": per SKU current quantity (stock dataset) combined with the units
 * sold over the last 30 days (runner call on `sales_items`), giving the average daily sales and
 * the days of coverage left. Products with stock but no sales get null coverage.
 *
 * The runner is injected as a proxy (see `di.xml`): it depends on the preset query pool holding
 * this class. Not `final` for that reason.
 */
class LowStockCoverageQuery implements PresetQueryInterface
{
    private const int SALES_WINDOW_DAYS = 30;
    private const string SALES_DATASET = 'sales_items';
    private const int SKU_BATCH = 1000;
    private const string STOCK_SOURCE = 'mysql';

    public function __construct(
        private readonly DataSourcePool $dataSourcePool,
        private readonly ReportRunnerInterface $reportRunner,
        private readonly ReportRequestFactory $reportRequestFactory,
        private readonly DatasetAccess $datasetAccess,
        private readonly DefinitionRegistry $definitionRegistry,
        private readonly Config $config,
        private readonly BundleChildUnitsLoader $bundleChildUnitsLoader,
    ) {
    }

    public function execute(ReportRequestInterface $request, ResolvedQuery $resolvedQuery): RawResult
    {
        $stock = $this->loadStock($request, $resolvedQuery);
        $stockRows = $stock->rows;
        $statements = (int) ($stock->meta['sql_query_count'] ?? 0);

        $warnings = $stock->warnings;
        $unitsSold = null;
        if ($this->datasetAccess->isAllowed($this->definitionRegistry->getDataset(self::SALES_DATASET))) {
            $unitsSold = $this->loadUnitsSold($request, $resolvedQuery, $statements, $warnings);
        } else {
            $warnings[] = (string) new Phrase(
                'Sales data is not available with your permissions: coverage columns are empty.'
            );
        }

        if ($unitsSold && $stock->totalRowCount > \count($stockRows)) {
            // the stock query stopped at max_rows, in SKU order: read the products sold it left out, the only ones
            // with a coverage
            $missing = $this->loadMissingStock($request, $resolvedQuery, $stockRows, $unitsSold, $statements);
            array_push($stockRows, ...$missing);
        }

        $rows = [];
        foreach ($stockRows as $stockRow) {
            $sku = (string) $stockRow['dims_raw']['sku'];
            $qty = (float) ($stockRow['metrics']['qty_on_hand'] ?? 0);
            if ($qty > 0) {
                $rows[] = $this->buildRow($stockRow, $qty, $unitsSold === null ? null : ($unitsSold[$sku] ?? 0.0));
            }
        }
        usort($rows, $this->compareCoverage(...));
        // the stock read by SKU comes on top of max_rows: keep the lowest coverage, as the truncation warning says
        $rows = \array_slice($rows, 0, $this->config->getMaxRows());

        return new RawResult(
            \array_slice($rows, $resolvedQuery->offset, $resolvedQuery->limit),
            ['metrics' => [
                'qty_on_hand' => array_sum(array_column(array_column($rows, 'metrics'), 'qty_on_hand')),
            ]],
            \count($rows),
            array_values(array_unique($warnings)),
            ['sql_query_count' => $statements],
        );
    }

    /**
     * Stock of the products sold that are not in the given rows, read by SKU in batches.
     *
     * The database compares SKUs without case: a product sold as "abc" and renamed to "ABC" can be in the given rows,
     * or come back for two SKUs. Each SKU is returned once, as the catalog has it.
     *
     * @param array<int,array{dims:array<string,string>,dims_raw:array<string,string|null>,metrics:array<string,float|int|null>}> $stockRows
     * @param array<string,float> $unitsSold
     * @return array<int,array{dims:array<string,string>,dims_raw:array<string,string|null>,metrics:array<string,float|int|null>}>
     */
    private function loadMissingStock(
        ReportRequestInterface $request,
        ResolvedQuery $resolvedQuery,
        array $stockRows,
        array $unitsSold,
        int &$statements,
    ): array {
        // SKUs made of digits only are integers as array keys
        $known = array_map(static fn (array $row): string => (string) $row['dims_raw']['sku'], $stockRows);
        $seen = array_fill_keys($known, true);
        $missing = array_diff(array_map(strval(...), array_keys($unitsSold)), $known);

        $rows = [];
        foreach (array_chunk($missing, max(1, min(self::SKU_BATCH, $this->config->getMaxRows()))) as $skus) {
            $filter = new FilterCondition('sku', FilterOperator::IN, $skus);
            $stock = $this->loadStock($request, $resolvedQuery, [$filter]);
            $statements += (int) ($stock->meta['sql_query_count'] ?? 0);
            foreach ($stock->rows as $row) {
                $sku = (string) $row['dims_raw']['sku'];
                if (!isset($seen[$sku])) {
                    $seen[$sku] = true;
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * @param FilterCondition[] $filters Added to those of the request
     */
    private function loadStock(
        ReportRequestInterface $request,
        ResolvedQuery $resolvedQuery,
        array $filters = [],
    ): RawResult {
        $source = $this->dataSourcePool->get(self::STOCK_SOURCE)
            ?? throw new NoSourceAvailableException(new Phrase('The MySQL data source is not available.'));

        $stockQuery = new ResolvedQuery(
            $resolvedQuery->dataset,
            ['qty_on_hand'],
            $this->stockDimensions($resolvedQuery),
            [...$resolvedQuery->filters, ...$filters],
            null,
            $resolvedQuery->storeIds,
            [],
            null,
            0,
            $resolvedQuery->scope,
        );

        return $source->execute($request, $stockQuery);
    }

    /**
     * Mandatory `sku` plus `product_id`, which is 1:1 with it. Other dimensions (e.g. `source_code`)
     * would split stock rows and make `execute()` count the per-SKU units sold several times.
     *
     * @return DimensionSelection[]
     */
    private function stockDimensions(ResolvedQuery $resolvedQuery): array
    {
        $dimensions = [new DimensionSelection('sku')];
        foreach ($resolvedQuery->dimensions as $dimension) {
            if ($dimension->code === 'product_id') {
                $dimensions[] = $dimension;
            }
        }

        return $dimensions;
    }

    /**
     * @param int $statements Incremented by the SQL statements of the nested sales report
     * @param string[] $warnings Receives the warnings of the nested queries
     * @return array<string,float> Units sold in the window, by simple SKU, bundle children included.
     */
    private function loadUnitsSold(
        ReportRequestInterface $request,
        ResolvedQuery $resolvedQuery,
        int &$statements,
        array &$warnings,
    ): array {
        $salesRequest = $this->reportRequestFactory->fromArray([
            'dataset' => self::SALES_DATASET,
            'metrics' => ['units_sold'],
            'dimensions' => [['code' => 'sku', 'granularity' => null]],
            'dateRange' => ['type' => 'last_30_days'],
            'storeIds' => $request->getStoreIds(),
            'limit' => $this->config->getMaxRows(),
        ]);

        $unitsSold = [];
        $salesResult = $this->reportRunner->run($salesRequest);
        $statements += (int) ($salesResult->getMeta()['sql_query_count'] ?? 0);
        array_push($warnings, ...$salesResult->getWarnings());
        foreach ($salesResult->getRows() as $row) {
            $unitsSold[(string) $row['dims_raw']['sku']] = (float) ($row['metrics']['units_sold'] ?? 0);
        }

        $bundleChildren = $this->bundleChildUnitsLoader->load($request->getStoreIds(), $resolvedQuery->scope);
        $statements++;
        array_push($warnings, ...$bundleChildren['warnings']);
        foreach ($bundleChildren['units'] as $sku => $units) {
            $unitsSold[(string) $sku] = ($unitsSold[(string) $sku] ?? 0.0) + $units;
        }

        return $unitsSold;
    }

    /**
     * @param array{dims: array<string,string>, dims_raw: array<string,?string>, metrics: array<string,int|float|null>} $stockRow
     * @return array{dims: array<string,string>, dims_raw: array<string,?string>, metrics: array<string,int|float|null>}
     */
    private function buildRow(array $stockRow, float $qty, ?float $unitsSold): array
    {
        $average = $unitsSold === null ? null : $unitsSold / self::SALES_WINDOW_DAYS;

        return [
            'dims' => $stockRow['dims'],
            'dims_raw' => $stockRow['dims_raw'],
            'metrics' => [
                'qty_on_hand' => $qty,
                'units_sold_30d' => $unitsSold,
                'avg_daily_sales' => $average,
                'coverage_days' => $average !== null && $average > 0 ? $qty / $average : null,
            ],
        ];
    }

    /**
     * Coverage ascending, products without coverage last.
     *
     * @param array{metrics: array<string,int|float|null>} $left
     * @param array{metrics: array<string,int|float|null>} $right
     */
    private function compareCoverage(array $left, array $right): int
    {
        $leftCoverage = $left['metrics']['coverage_days'];
        $rightCoverage = $right['metrics']['coverage_days'];
        if ($leftCoverage === null || $rightCoverage === null) {
            return ($leftCoverage === null) <=> ($rightCoverage === null);
        }

        return $leftCoverage <=> $rightCoverage;
    }
}
