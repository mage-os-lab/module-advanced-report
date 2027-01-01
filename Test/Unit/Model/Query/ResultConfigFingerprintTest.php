<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Test\Unit\Model\Query;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\Definition\Dataset;
use MageOS\AdvancedReport\Model\Definition\Field;
use MageOS\AdvancedReport\Model\Definition\FieldType;
use MageOS\AdvancedReport\Model\Definition\SourceMapping;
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
            $fingerprint->get($this->dataset(), true),
        );
    }

    public function testItReturnsTheSameFingerprintWhenReportAttributesAreConfiguredInADifferentOrder(): void
    {
        self::assertSame(
            $this->buildFingerprint(['brand', 'color'], '0')->get($this->dataset(), true),
            $this->buildFingerprint(['color', 'brand'], '0')->get($this->dataset(), true),
        );
    }

    public function testItKeepsTheFingerprintUnchangedWhenOnlyTheQueryTimeoutOrCacheTtlChanges(): void
    {
        self::assertSame(
            $this->buildFingerprint(['brand'], '0', 1000, 60, 600)->get($this->dataset(), true),
            $this->buildFingerprint(['brand'], '0', 9000, 5, 50)->get($this->dataset(), true),
        );
    }

    /**
     * The statuses left out by default are read from the database, so a cached report asks for them only when its
     * results depend on them.
     *
     * @param string[] $countedStatuses
     */
    #[DataProvider('statusPolicies')]
    public function testItReadsTheCanceledStatusesOnlyForReportsThatDependOnThem(
        string $dataset,
        bool $isPresetQuery,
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
        ))->get($this->loadReportDatasets()[$dataset], $isPresetQuery);

        self::assertSame($expected, isset($fingerprint['canceledStatuses']));
    }

    /**
     * @return array<string,array{string,bool,string[],bool}>
     */
    public static function statusPolicies(): array
    {
        return [
            'orders' => ['sales_orders', false, [], true],
            'order items' => ['sales_items', false, [], true],
            'customer orders' => ['customer_orders', false, [], true],
            'stock preset that reads orders' => ['catalog_stock', true, [], true],
            'stock' => ['catalog_stock', false, [], false],
            'search terms' => ['search_terms', false, [], false],
            'carts' => ['carts', false, [], false],
            'orders, statuses chosen' => ['sales_orders', false, ['complete'], false],
            'stock preset, statuses chosen' => ['catalog_stock', true, ['complete'], false],
        ];
    }

    public function testItReadsTheCanceledStatusesForAFirstOrderFieldWithoutTheStatusFilter(): void
    {
        $field = new Field(
            'is_first',
            'First',
            FieldType::BOOLEAN,
            ['mysql' => new SourceMapping(expressionProvider: 'first_order')]
        );

        self::assertArrayHasKey(
            'canceledStatuses',
            $this->buildFingerprint([], '0')->get($this->dataset([$field->code => $field]), false)
        );
    }

    /**
     * @param array<string,Field> $fields
     */
    private function dataset(array $fields = []): Dataset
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
            metrics: [],
            dimensions: [],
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
