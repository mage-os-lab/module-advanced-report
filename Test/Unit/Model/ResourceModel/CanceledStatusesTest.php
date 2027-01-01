<?php

declare(strict_types=1);

namespace MageOS\AdvancedReport\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\AdvancedReport\Model\Config;
use MageOS\AdvancedReport\Model\DataSource\Mysql\CountedStatusCondition;
use MageOS\AdvancedReport\Model\DataSource\Mysql\Guardrails;
use MageOS\AdvancedReport\Model\DataSource\Mysql\ReportConnection;
use MageOS\AdvancedReport\Model\ResourceModel\CanceledStatuses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CanceledStatuses::class)]
#[CoversClass(CountedStatusCondition::class)]
final class CanceledStatusesTest extends TestCase
{
    public function testItAddsTheCustomStatusesToCanceledAndReadsThemOnce(): void
    {
        $statuses = $this->subject(['canceled', 'not_paid']);

        self::assertSame(['canceled', 'not_paid'], $statuses->get());
        self::assertSame(['canceled', 'not_paid'], $statuses->get());
    }

    public function testItAlwaysHoldsCanceled(): void
    {
        self::assertSame(['canceled'], $this->subject([])->get());
    }

    public function testTheDefaultConditionExcludesEveryCanceledStatus(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getCountedStatuses')->willReturn([]);
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, array $values): string => str_replace('?', implode(',', $values), $text)
        );

        self::assertSame(
            'o.status NOT IN (canceled,not_paid)',
            (new CountedStatusCondition($config, $this->subject(['not_paid'])))->build('o.status', $connection)
        );
    }

    /**
     * @param string[] $found
     */
    private function subject(array $found): CanceledStatuses
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'group', 'having', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('__toString')->willReturn('SQL');
        $select->method('getBind')->willReturn([]);
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchCol')->with('T:SQL', [])->willReturn($found);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnectionByName')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $config = $this->createStub(Config::class);
        $config->method('getConnectionName')->willReturn('report');
        $guardrails = $this->createStub(Guardrails::class);
        $guardrails->method('applyTimeout')->willReturnCallback(static fn (string $sql): string => 'T:' . $sql);

        return new CanceledStatuses($resource, new ReportConnection($resource, $config), $guardrails);
    }
}
