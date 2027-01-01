<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\Query;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\AdvancedReport\Api\PresetQueryInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\DataSource\Mysql\ImplicitFilterPool;
use MageOS\AdvancedReport\Model\Preset\IgnoresOrderStatusInterface;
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
     * @param ResolvedQuery $query Query of the report
     * @param PresetQueryInterface|null $presetQuery The preset query that computes the report, if it has one
     * @return array<string,mixed>
     */
    public function get(ResolvedQuery $query, ?PresetQueryInterface $presetQuery): array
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
            ...($this->usesDefaultStatuses($query, $presetQuery)
                ? ['canceledStatuses' => $this->canceledStatuses->get()]
                : []),
        ];
    }

    /**
     * Whether the results depend on the statuses left out by default, which are read from the database: a cached
     * report that does not depend on them is served without a query.
     */
    private function usesDefaultStatuses(ResolvedQuery $query, ?PresetQueryInterface $presetQuery): bool
    {
        if ($this->config->getCountedStatuses() !== []) {
            return false;
        }
        // a preset query reads what it wants, whatever its dataset declares: low and dead stock read orders
        if ($presetQuery !== null && !$presetQuery instanceof IgnoresOrderStatusInterface) {
            return true;
        }

        return isset($query->dataset->implicitFilters[ImplicitFilterPool::COUNTED_STATUS])
            || $this->usesFirstOrderField($query);
    }

    /**
     * Whether a metric, dimension or filter of the query, not only its dataset, has a first order field.
     */
    private function usesFirstOrderField(ResolvedQuery $query): bool
    {
        $dataset = $query->dataset;
        $fieldCodes = array_map(static fn (FilterCondition $filter): string => $filter->field, $query->filters);
        foreach ($query->metrics as $code) {
            $fieldCodes[] = $dataset->metrics[$code]->fieldCode ?? null;
            $fieldCodes[] = $dataset->metrics[$code]->conditionFieldCode ?? null;
        }
        foreach ($query->dimensions as $selection) {
            $fieldCodes[] = $dataset->dimensions[$selection->code]->fieldCode ?? null;
        }

        foreach (array_filter($fieldCodes) as $fieldCode) {
            foreach ($dataset->fields[$fieldCode]->sourceMappings ?? [] as $mapping) {
                if ($mapping->expressionProvider === self::FIRST_ORDER_PROVIDER) {
                    return true;
                }
            }
        }

        return false;
    }
}
