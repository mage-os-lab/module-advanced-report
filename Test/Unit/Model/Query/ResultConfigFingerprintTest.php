<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Test\Unit\Model\Query;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\AdvancedReport\Api\Data\ReportRequestInterface;
use MageOS\AdvancedReport\Api\PresetQueryInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\Definition\AggregateFunction;
use MageOS\AdvancedReport\Model\Definition\Dataset;
use MageOS\AdvancedReport\Model\Definition\Dimension;
use MageOS\AdvancedReport\Model\Definition\Field;
use MageOS\AdvancedReport\Model\Definition\FieldType;
use MageOS\AdvancedReport\Model\Definition\FilterOperator;
use MageOS\AdvancedReport\Model\Definition\Metric;
use MageOS\AdvancedReport\Model\Definition\SourceMapping;
use MageOS\AdvancedReport\Model\Preset\DeadStockQuery;
use MageOS\AdvancedReport\Model\Preset\IgnoresOrderStatusInterface;
use MageOS\AdvancedReport\Model\Preset\LowStockCoverageQuery;
use MageOS\AdvancedReport\Model\Preset\NeverSoldQuery;
use MageOS\AdvancedReport\Model\Query\DimensionSelection;
use MageOS\AdvancedReport\Model\Query\FilterCondition;
use MageOS\AdvancedReport\Model\Query\RawResult;
use MageOS\AdvancedReport\Model\Query\ReportScope;
use MageOS\AdvancedReport\Model\Query\ResolvedQuery;
use MageOS\AdvancedReport\Model\Query\ResultConfigFingerprint;
use MageOS\AdvancedReport\Model\ResourceModel\CanceledStatuses;
use MageOS\AdvancedReport\Test\Unit\Etc\ReportDatasetsFixtureTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResultConfigFingerprint::class)]
final class ResultConfigFingerprintTest extends TestCase
{
    use ReportDatasetsFixtureTrait;

    public function testItIncludesAbandonedAfterHoursAndRecentCartHoursInTheResultConfigFingerprint(): void
    {
        $fingerprint = $this->buildFingerprint(['color', 'brand'], '2.50');

        self::assertSame(
            [
                'reportAttributes' => ['brand', 'color'],
                'deadStockDays' => 90,
                'maxRows' => 500,
                'connectionName' => 'default',
                'minQty' => '2.5',
                'abandonedAfterHours' => 24,
                'recentCartHours' => 48,
                'canceledStatuses' => ['canceled', 'not_paid'],
            ],
            $fingerprint->get($this->query($this->dataset()), $this->createStub(PresetQueryInterface::class)),
        );
    }

    public function testItReturnsTheSameFingerprintWhenReportAttributesAreConfiguredInADifferentOrder(): void
    {
        self::assertSame(
            $this->buildFingerprint(['brand', 'color'], '0')->get($this->query($this->dataset()), $this->createStub(PresetQueryInterface::class)),
            $this->buildFingerprint(['color', 'brand'], '0')->get($this->query($this->dataset()), $this->createStub(PresetQueryInterface::class)),
        );
    }

    public function testItKeepsTheFingerprintUnchangedWhenOnlyTheQueryTimeoutOrCacheTtlChanges(): void
    {
        self::assertSame(
            $this->buildFingerprint(['brand'], '0', 1000, 60, 600)->get($this->query($this->dataset()), $this->createStub(PresetQueryInterface::class)),
            $this->buildFingerprint(['brand'], '0', 9000, 5, 50)->get($this->query($this->dataset()), $this->createStub(PresetQueryInterface::class)),
        );
    }

    /**
     * The statuses left out by default are read from the database, so a cached report asks for them only when its
     * results depend on them.
     *
     * @param class-string<PresetQueryInterface>|null $presetQuery
     * @param string[] $countedStatuses
     */
    #[DataProvider('statusPolicies')]
    public function testItReadsTheCanceledStatusesOnlyForReportsThatDependOnThem(
        string $dataset,
        ?string $presetQuery,
        array $countedStatuses,
        bool $expected,
    ): void {
        $canceledStatuses = $this->createMock(CanceledStatuses::class);
        $canceledStatuses->expects($expected ? self::once() : self::never())->method('get')->willReturn(['canceled']);
        $config = $this->createStub(Config::class);
        $config->method('getCountedStatuses')->willReturn($countedStatuses);

        $fingerprint = (new ResultConfigFingerprint(
            $config,
            $this->createStub(ScopeConfigInterface::class),
            $canceledStatuses
        ))->get(
            $this->query($this->loadReportDatasets()[$dataset]),
            $presetQuery === null ? null : (new \ReflectionClass($presetQuery))->newInstanceWithoutConstructor()
        );

        self::assertSame($expected, isset($fingerprint['canceledStatuses']));
    }

    /**
     * @return array<string,array{string,class-string<PresetQueryInterface>|null,string[],bool}>
     */
    public static function statusPolicies(): array
    {
        return [
            'orders' => ['sales_orders', null, [], true],
            'order items' => ['sales_items', null, [], true],
            'customer orders' => ['customer_orders', null, [], true],
            'low stock' => ['catalog_stock', LowStockCoverageQuery::class, [], true],
            'dead stock' => ['catalog_stock', DeadStockQuery::class, [], true],
            'never sold' => ['catalog_stock', NeverSoldQuery::class, [], false],
            'never sold, dataset with counted statuses' => ['sales_orders', NeverSoldQuery::class, [], false],
            'stock' => ['catalog_stock', null, [], false],
            'search terms' => ['search_terms', null, [], false],
            'carts' => ['carts', null, [], false],
            'orders, statuses chosen' => ['sales_orders', null, ['complete'], false],
            'dead stock, statuses chosen' => ['catalog_stock', DeadStockQuery::class, ['complete'], false],
        ];
    }

    /**
     * @param string[] $metrics
     * @param string[] $dimensions
     * @param string[] $filters
     */
    #[DataProvider('firstOrderQueries')]
    public function testAFirstOrderFieldOfTheQueryCountsOnlyWithoutAPresetQuery(
        array $metrics,
        array $dimensions,
        array $filters,
        bool $expected,
    ): void {
        $metric = static fn (string $code, string $field, ?string $condition = null): Metric => new Metric(
            $code,
            $code,
            null,
            'integer',
            false,
            false,
            AggregateFunction::SUM,
            $field,
            $condition
        );
        $dataset = $this->dataset(
            [
                'order_id' => new Field('order_id', 'Order', FieldType::ID, ['mysql' => new SourceMapping('main.entity_id')]),
                'is_first' => new Field(
                    'is_first',
                    'First',
                    FieldType::BOOLEAN,
                    ['mysql' => new SourceMapping(expressionProvider: 'first_order')]
                ),
            ],
            [
                'orders' => $metric('orders', 'order_id'),
                'first_orders' => $metric('first_orders', 'is_first'),
                'orders_if_first' => $metric('orders_if_first', 'order_id', 'is_first'),
            ],
            [
                'order' => new Dimension('order', 'Order', 'order_id'),
                'customer_type' => new Dimension('customer_type', 'Customer type', 'is_first'),
            ]
        );
        $query = $this->query(
            $dataset,
            $metrics,
            array_map(static fn (string $code): DimensionSelection => new DimensionSelection($code), $dimensions),
            array_map(
                static fn (string $field): FilterCondition => new FilterCondition($field, FilterOperator::EQ, '1'),
                $filters
            )
        );

        $fingerprint = $this->buildFingerprint([], '0');

        self::assertSame($expected, isset($fingerprint->get($query, null)['canceledStatuses']));
        self::assertArrayNotHasKey('canceledStatuses', $fingerprint->get($query, $this->markedPresetQuery()));
        self::assertArrayHasKey(
            'canceledStatuses',
            $fingerprint->get($query, $this->createStub(PresetQueryInterface::class))
        );
    }

    private function markedPresetQuery(): PresetQueryInterface
    {
        return new class() implements PresetQueryInterface, IgnoresOrderStatusInterface {
            public function execute(ReportRequestInterface $request, ResolvedQuery $resolvedQuery): RawResult
            {
                return new RawResult(rows: [], totals: ['metrics' => []], totalRowCount: 0);
            }
        };
    }

    /**
     * @return array<string,array{string[],string[],string[],bool}>
     */
    public static function firstOrderQueries(): array
    {
        return [
            'only declared by the dataset' => [['orders'], ['order'], ['order_id'], false],
            'metric' => [['orders', 'first_orders'], [], [], true],
            'condition of a metric' => [['orders_if_first'], [], [], true],
            'dimension' => [['orders'], ['customer_type'], [], true],
            'filter' => [['orders'], [], ['is_first'], true],
        ];
    }

    /**
     * @param array<string,Field> $fields
     * @param array<string,Metric> $metrics
     * @param array<string,Dimension> $dimensions
     */
    private function dataset(array $fields = [], array $metrics = [], array $dimensions = []): Dataset
    {
        return new Dataset(
            code: 'any',
            label: 'Any',
            aclResource: 'MageOS_AdvancedReport::sales',
            area: 'sales',
            dateless: false,
            baseTable: 'sales_order',
            baseAlias: 'main',
            baseProvider: null,
            implicitFilters: [],
            fields: $fields,
            joins: [],
            metrics: $metrics,
            dimensions: $dimensions,
        );
    }

    /**
     * @param string[] $metrics
     * @param DimensionSelection[] $dimensions
     * @param FilterCondition[] $filters
     */
    private function query(Dataset $dataset, array $metrics = [], array $dimensions = [], array $filters = []): ResolvedQuery
    {
        return new ResolvedQuery(
            $dataset,
            $metrics,
            $dimensions,
            $filters,
            null,
            [],
            [],
            null,
            0,
            new ReportScope(null, 'UTC', 0, ['UTC'])
        );
    }

    /**
     * @param string[] $attributes
     */
    private function buildFingerprint(
        array $attributes,
        string $minQty,
        int $timeoutMs = 1000,
        int $ttlOpen = 60,
        int $ttlClosed = 600,
    ): ResultConfigFingerprint {
        $config = $this->createStub(Config::class);
        $config->method('getReportAttributes')->willReturn($attributes);
        $config->method('getDeadStockDays')->willReturn(90);
        $config->method('getAbandonedAfterHours')->willReturn(24);
        $config->method('getRecentCartHours')->willReturn(48);
        $config->method('getMaxRows')->willReturn(500);
        $config->method('getConnectionName')->willReturn('default');
        $config->method('getQueryTimeoutMs')->willReturn($timeoutMs);
        $config->method('getCacheTtlOpenPeriod')->willReturn($ttlOpen);
        $config->method('getCacheTtlClosedPeriod')->willReturn($ttlClosed);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([['cataloginventory/item_options/min_qty', 'default', null, $minQty]]);

        $canceledStatuses = $this->createStub(CanceledStatuses::class);
        $canceledStatuses->method('get')->willReturn(['canceled', 'not_paid']);

        return new ResultConfigFingerprint($config, $scopeConfig, $canceledStatuses);
    }
}
