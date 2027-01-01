<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\Query;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\DataSource\Mysql\ImplicitFilterPool;
use MageOS\AdvancedReport\Model\Definition\Dataset;
use MageOS\AdvancedReport\Model\ResourceModel\CanceledStatuses;

/**
 * Snapshot of every setting that changes report results (not just their presentation), so it
 * can be part of the result cache key: a change made outside the admin config save then
 * produces a new key instead of serving a stale entry until the TTL.
 */
class ResultConfigFingerprint
{
    private const string XML_PATH_MIN_QTY = 'cataloginventory/item_options/min_qty';

    private const string FIRST_ORDER_PROVIDER = 'first_order';

    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly CanceledStatuses $canceledStatuses,
    ) {
    }

    /**
     * @param Dataset $dataset Dataset of the report
     * @param bool $isPresetQuery Whether a preset query of its own computes the report
     * @return array<string,mixed>
     */
    public function get(Dataset $dataset, bool $isPresetQuery): array
    {
        $reportAttributes = $this->config->getReportAttributes();
        sort($reportAttributes);

        return [
            'reportAttributes' => $reportAttributes,
            'deadStockDays' => $this->config->getDeadStockDays(),
            'maxRows' => $this->config->getMaxRows(),
            'connectionName' => $this->config->getConnectionName(),
            'minQty' => (string) (float) $this->scopeConfig->getValue(self::XML_PATH_MIN_QTY),
            'abandonedAfterHours' => $this->config->getAbandonedAfterHours(),
            'recentCartHours' => $this->config->getRecentCartHours(),
            ...($this->usesDefaultStatuses($dataset, $isPresetQuery)
                ? ['canceledStatuses' => $this->canceledStatuses->get()]
                : []),
        ];
    }

    /**
     * Whether the results depend on the statuses left out by default, which are read from the database: a cached
     * report that does not depend on them is served without a query.
     *
     * A preset query reads what it wants, whatever its dataset declares: low, dead and never sold stock read orders.
     */
    private function usesDefaultStatuses(Dataset $dataset, bool $isPresetQuery): bool
    {
        if ($this->config->getCountedStatuses() !== []) {
            return false;
        }
        if ($isPresetQuery || isset($dataset->implicitFilters[ImplicitFilterPool::COUNTED_STATUS])) {
            return true;
        }
        foreach ($dataset->fields as $field) {
            foreach ($field->sourceMappings as $mapping) {
                if ($mapping->expressionProvider === self::FIRST_ORDER_PROVIDER) {
                    return true;
                }
            }
        }

        return false;
    }
}
