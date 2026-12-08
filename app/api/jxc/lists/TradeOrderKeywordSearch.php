<?php

declare(strict_types=1);

namespace app\api\jxc\lists;

use think\db\Query;
use think\facade\Db;

final class TradeOrderKeywordSearch
{
    private string $pattern;

    public function __construct(
        private int $tenantId,
        private string $orderType,
        private string $keyword,
        private bool $includeGoods
    ) {
        $this->pattern = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    public function apply(Query $orders, string $partyField): void
    {
        if ($this->keyword === '') {
            return;
        }

        $orderTable = $orders->getTable();
        $orders->where(function (Query $match) use ($partyField, $orderTable): void {
            if (!$this->includeGoods) {
                $pattern = '%' . $this->keyword . '%';
                $match->whereLike('order_sn', $pattern)->whereOr($partyField, 'like', $pattern);
                return;
            }

            $match->whereRaw("order_sn LIKE ? ESCAPE '!'", [$this->pattern])
                ->whereOrRaw("{$partyField} LIKE ? ESCAPE '!'", [$this->pattern]);
            $this->addLineMatch($match, $this->goodsRows(), $orderTable);
            if ($this->orderType === 'sales') {
                $this->addLineMatch($match, $this->ticketRows(), $orderTable);
            }
        });
    }

    public function appendMatches(array $orders): array
    {
        if (!$this->includeGoods || $this->keyword === '' || !$orders) {
            return $orders;
        }

        $orderIds = array_column($orders, 'id');
        $rows = $this->goodsRows()
            ->whereIn('search_line.order_id', $orderIds)
            ->field('search_line.order_id, search_line.name AS matched_name')
            ->order('search_line.id', 'asc')
            ->select()->toArray();
        if ($this->orderType === 'sales') {
            $tickets = $this->ticketRows()
                ->whereIn('search_line.order_id', $orderIds)
                ->field('search_line.order_id, ticket_line.ticket_goods_name AS matched_name')
                ->order('search_line.id', 'asc')
                ->select()->toArray();
            $rows = array_merge($rows, $tickets);
        }

        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int)$row['order_id']][] = (string)$row['matched_name'];
        }
        foreach ($orders as &$order) {
            $order['matched_goods_names'] = array_values(array_unique($byOrder[(int)$order['id']] ?? []));
        }
        unset($order);
        return $orders;
    }

    private function addLineMatch(Query $orders, Query $lines, string $orderTable): void
    {
        $lines->whereColumn('search_line.order_id', $orderTable . '.id')->field('search_line.id');
        // The closure form substitutes values via fetchSql. Transfer the subquery bindings to the parent instead.
        $lines->parseOptions();
        $sql = $lines->getConnection()->getBuilder()->select($lines);
        $orders->whereExists(Db::raw($sql, $lines->getBind()), 'OR');
    }

    private function goodsRows(): Query
    {
        return $this->orderLines()->whereRaw("search_line.name LIKE ? ESCAPE '!'", [$this->pattern]);
    }

    private function ticketRows(): Query
    {
        // Match the effective ticket name to an actual line of this order, including its warehouse.
        return $this->orderLines()
            ->join('sales_order ticket_order', 'ticket_order.id = search_line.order_id')
            ->join('customer_report_sales_document ticket_document', 'ticket_document.report_id = ticket_order.source_id')
            ->join([Db::raw(<<<'SQL'
JSON_TABLE(ticket_document.snapshot, '$.lines[*]' COLUMNS (
    report_item_id BIGINT PATH '$.report_item_id',
    warehouse_id BIGINT PATH '$.warehouse_id',
    ticket_goods_name VARCHAR(200) PATH '$.ticket_goods_name'
)) AS ticket_line
SQL)], 'ticket_line.report_item_id = search_line.source_line_id')
            ->whereColumn('ticket_order.tenant_id', 'search_line.tenant_id')
            ->whereColumn('ticket_document.tenant_id', 'search_line.tenant_id')
            ->whereColumn('ticket_line.warehouse_id', 'ticket_order.warehouse_id')
            ->where('ticket_order.source_type', 'customer_report')
            ->where('ticket_document.status', 'issued')
            ->where('search_line.source_line_type', 'customer_report_item')
            ->whereRaw("ticket_line.ticket_goods_name LIKE ? ESCAPE '!'", [$this->pattern]);
    }

    private function orderLines(): Query
    {
        return Db::name('order_goods')->alias('search_line')
            ->where('search_line.tenant_id', $this->tenantId)
            ->where('search_line.order_type', $this->orderType);
    }
}
