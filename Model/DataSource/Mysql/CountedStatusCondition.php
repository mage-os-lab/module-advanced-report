<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\DataSource\Mysql;

use Magento\Framework\DB\Adapter\AdapterInterface;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\ResourceModel\CanceledStatuses;

/**
 * SQL condition selecting the order statuses counted as sales.
 */
class CountedStatusCondition
{
    public function __construct(
        private readonly Config $config,
        private readonly CanceledStatuses $canceledStatuses,
    ) {
    }

    /**
     * Condition on the given status expression: configured statuses, or everything but the canceled ones.
     *
     * @param string $statusExpression
     * @param AdapterInterface $connection
     */
    public function build(string $statusExpression, AdapterInterface $connection): string
    {
        $statuses = $this->config->getCountedStatuses();
        if ($statuses === []) {
            return $connection->quoteInto($statusExpression . ' NOT IN (?)', $this->canceledStatuses->get());
        }

        return $connection->quoteInto($statusExpression . ' IN (?)', $statuses);
    }
}
