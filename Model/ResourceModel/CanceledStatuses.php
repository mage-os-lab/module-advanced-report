<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use MageOS\AdvancedReport\Model\DataSource\Mysql\Guardrails;
use MageOS\AdvancedReport\Model\DataSource\Mysql\ReportConnection;

/**
 * Order statuses that only canceled orders can have: "canceled" and the statuses a store assigned to that state alone.
 */
class CanceledStatuses
{
    /** @var string[]|null */
    private ?array $statuses = null;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ReportConnection $reportConnection,
        private readonly Guardrails $guardrails,
    ) {
    }

    /**
     * @return string[] "canceled" first, the others in alphabetical order
     */
    public function get(): array
    {
        return $this->statuses ??= $this->load();
    }

    /**
     * @return string[]
     */
    private function load(): array
    {
        $connection = $this->reportConnection->get();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_order_status_state'), ['status'])
            ->group('status')
            ->having('MIN(state) = ?', Order::STATE_CANCELED)
            ->having('MAX(state) = ?', Order::STATE_CANCELED)
            ->order('status');
        $custom = array_map(
            strval(...),
            $connection->fetchCol($this->guardrails->applyTimeout((string) $select), $select->getBind())
        );

        return array_values(array_unique([Order::STATE_CANCELED, ...$custom]));
    }
}
