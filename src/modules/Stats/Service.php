<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Stats;

use ClientFence\InjectionAwareInterface;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View statistics'),
                'description' => __trans('Allows the staff member to view system statistics and charts.'),
            ],
        ];
    }

    public function getSummary(): array
    {
        $stats = [];

        $dbal = $this->di['dbal'];

        // ClientFence core patch: every count keeps to the sites the staff member may view (siteSql()).
        $total_query = 'SELECT COUNT(1) FROM :table WHERE 1 = 1';
        $yeste_query = "SELECT COUNT(1) FROM :table WHERE DATE_FORMAT(`created_at`, '%Y-%m-%d') = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
        $today_query = "SELECT COUNT(1) FROM :table WHERE DATE_FORMAT(`created_at`, '%Y-%m-%d') = CURDATE()";
        $month_query = "SELECT COUNT(1) FROM :table WHERE DATE_FORMAT(`created_at`, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m')";
        $last_month_query = "SELECT COUNT(1) FROM :table WHERE created_at BETWEEN DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01') AND DATE_FORMAT(NOW() ,'%Y-%m-01')";

        // client stats
        $table = 'client';
        $result = $dbal->executeQuery(str_replace(':table', $table, $total_query) . $this->siteSql($table));
        $stats['clients_total'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $today_query) . $this->siteSql($table));
        $stats['clients_today'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $yeste_query) . $this->siteSql($table));
        $stats['clients_yesterday'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $month_query) . $this->siteSql($table));
        $stats['clients_this_month'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $last_month_query) . $this->siteSql($table));
        $stats['clients_last_month'] = $result->fetchOne();

        // orders stats
        $table = 'client_order';
        $result = $dbal->executeQuery(str_replace(':table', $table, $total_query) . $this->siteSql($table));
        $stats['orders_total'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $today_query) . $this->siteSql($table));
        $stats['orders_today'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $yeste_query) . $this->siteSql($table));
        $stats['orders_yesterday'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $month_query) . $this->siteSql($table));
        $stats['orders_this_month'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $last_month_query) . $this->siteSql($table));
        $stats['orders_last_month'] = $result->fetchOne();

        // invoice stats
        $table = 'invoice';
        $result = $dbal->executeQuery(str_replace(':table', $table, $total_query) . $this->siteSql($table));
        $stats['invoices_total'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $today_query) . $this->siteSql($table));
        $stats['invoices_today'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $yeste_query) . $this->siteSql($table));
        $stats['invoices_yesterday'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $month_query) . $this->siteSql($table));
        $stats['invoices_this_month'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $last_month_query) . $this->siteSql($table));
        $stats['invoices_last_month'] = $result->fetchOne();

        // ticket stats
        $table = 'support_ticket';
        $result = $dbal->executeQuery(str_replace(':table', $table, $total_query) . $this->siteSql($table));
        $stats['tickets_total'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $today_query) . $this->siteSql($table));
        $stats['tickets_today'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $yeste_query) . $this->siteSql($table));
        $stats['tickets_yesterday'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $month_query) . $this->siteSql($table));
        $stats['tickets_this_month'] = $result->fetchOne();

        $result = $dbal->executeQuery(str_replace(':table', $table, $last_month_query) . $this->siteSql($table));
        $stats['tickets_last_month'] = $result->fetchOne();

        return $stats;
    }

    public function getSummaryIncome(): array
    {
        $stats = [];

        $dbal = $this->di['dbal'];

        // ClientFence core patch: the income of the sites the staff member may view (siteSql()).
        $total_query = "SELECT (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS income FROM invoice WHERE approved = 1 AND (status = 'paid' OR status = 'refunded')";
        $yeste_query = "SELECT (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS income FROM invoice WHERE approved = 1 AND (status = 'paid' OR status = 'refunded') AND DATE_FORMAT(`paid_at`, '%Y-%m-%d') = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
        $today_query = "SELECT (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS income FROM invoice WHERE approved = 1 AND (status = 'paid' OR status = 'refunded') AND DATE_FORMAT(`paid_at`, '%Y-%m-%d') = CURDATE()";
        $month_query = "SELECT (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS income FROM invoice WHERE approved = 1 AND (status = 'paid' OR status = 'refunded') AND DATE_FORMAT(`paid_at`, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m')";
        $last_month_query = "SELECT (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS income FROM invoice WHERE approved = 1 AND (status = 'paid' OR status = 'refunded') AND paid_at BETWEEN DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01') AND DATE_FORMAT(NOW() ,'%Y-%m-01')";

        $result = $dbal->executeQuery($total_query . $this->siteSql('invoice'));
        $stats['total'] = $result->fetchOne();

        $result = $dbal->executeQuery($today_query . $this->siteSql('invoice'));
        $stats['today'] = $result->fetchOne();

        $result = $dbal->executeQuery($yeste_query . $this->siteSql('invoice'));
        $stats['yesterday'] = $result->fetchOne();

        $result = $dbal->executeQuery($month_query . $this->siteSql('invoice'));
        $stats['this_month'] = $result->fetchOne();

        $result = $dbal->executeQuery($last_month_query . $this->siteSql('invoice'));
        $stats['last_month'] = $result->fetchOne();

        return $stats;
    }

    public function getOrdersStatuses($data)
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->counter();
        unset($c['total']);

        return $c;
    }

    public function getProductSummary($data)
    {
        $dbal = $this->di['dbal'];

        $query = "SELECT p.id, p.title, COUNT(o.id) as orders
                FROM `client_order` o
                RIGHT JOIN `product` p ON(p.id = o.product_id)
                WHERE o.status = 'active'" . $this->siteSql('client_order', 'o') . "
                GROUP BY o.product_id
                ORDER BY orders DESC
                ";

        $result = $dbal->executeQuery($query);

        return $result->fetchAllAssociative();
    }

    public function getProductSales($data)
    {
        [$time_from, $time_to] = $this->_getDateInterval($data);

        $dbal = $this->di['dbal'];

        $query = 'SELECT title, COUNT(product_id) as sales
                FROM `client_order`
                WHERE status = :status
                AND `created_at` BETWEEN :date_from AND :date_to' . $this->siteSql('client_order') . '
                GROUP BY product_id
                ';

        $result = $dbal->executeQuery($query, [
            'status' => 'active',
            'date_from' => date('Y-m-d', $time_from),
            'date_to' => date('Y-m-d 23:59:59', $time_to),
        ]);

        return $result->fetchAllKeyValue();
    }

    public function incomeAndRefundStats($data)
    {
        $dbal = $this->di['dbal'];

        $query = 'SELECT COALESCE(SUM(base_refund), 0) AS `refund`, COALESCE(SUM(base_income), 0) AS `income`
                FROM `invoice`
                WHERE approved = 1
                AND (status = :status1 OR status = :status2)' . $this->siteSql('invoice') . '
                ';

        $result = $dbal->executeQuery($query, [
            'status1' => \Model_Invoice::STATUS_PAID,
            'status2' => \Model_Invoice::STATUS_REFUNDED,
        ]);

        $results = $result->fetchAllAssociative();

        return $results[0];
    }

    public function getRefunds($data)
    {
        [$time_from, $time_to] = $this->_getDateInterval($data);

        $dbal = $this->di['dbal'];

        $query = "SELECT DATE_FORMAT(`created_at`, '%Y-%m-%d') AS `date`, COALESCE(SUM(base_refund), 0) AS `refund`
                FROM `invoice`
                WHERE `created_at` BETWEEN :date_from AND :date_to
                AND approved = 1
                AND status = :status" . $this->siteSql('invoice') . '
                GROUP BY `date`';

        $result = $dbal->executeQuery($query, [
            'status' => \Model_Invoice::STATUS_REFUNDED,
            'date_from' => date('Y-m-d', $time_from),
            'date_to' => date('Y-m-d 23:59:59', $time_to),
        ]);

        $results = $result->fetchAllKeyValue();

        return $this->_genFlotArrayFloat($results, $time_from, $time_to);
    }

    public function getIncome($data)
    {
        [$time_from, $time_to] = $this->_getDateInterval($data);

        $dbal = $this->di['dbal'];

        $query = "SELECT DATE_FORMAT(`paid_at`, '%Y-%m-%d') AS `date`, (COALESCE(SUM(base_income), 0) - COALESCE(SUM(base_refund), 0)) AS `income`
                FROM `invoice`
                WHERE `paid_at` BETWEEN :date_from AND :date_to
                AND approved = 1
                AND status = :status" . $this->siteSql('invoice') . '
                GROUP BY `date`';

        $result = $dbal->executeQuery($query, [
            'status' => \Model_Invoice::STATUS_PAID,
            'date_from' => date('Y-m-d', $time_from),
            'date_to' => date('Y-m-d 23:59:59', $time_to),
        ]);

        $results = $result->fetchAllKeyValue();

        return $this->_genFlotArrayFloat($results, $time_from, $time_to);
    }

    public function getClientCountries($data)
    {
        $limit = (int) ($data['limit'] ?? 10);
        $q = "
            SELECT country, COUNT(id) as clients
            FROM `client`
            WHERE 1 = 1{$this->siteSql('client')}
            GROUP BY `country`
            ORDER BY clients DESC
            LIMIT $limit
        ";
        $dbal = $this->di['dbal'];
        $result = $dbal->executeQuery($q);

        return $result->fetchAllKeyValue();
    }

    public function getSalesByCountry($data)
    {
        $limit = (int) ($data['limit'] ?? 10);
        $q = "
            SELECT buyer_country, COUNT(id) as sales
            FROM `invoice`
            WHERE status = 'paid'{$this->siteSql('invoice')}
            GROUP BY `buyer_country`
            ORDER BY sales DESC
            LIMIT $limit
        ";
        $dbal = $this->di['dbal'];
        $result = $dbal->executeQuery($q);

        return $result->fetchAllKeyValue();
    }

    // ClientFence core patch: " AND <condition>" keeping a RECORDS table (alias `$alias`) to the sites the staff member may view (ClientFence\Site::staffSql()), else ''.
    private function siteSql(string $table, ?string $alias = null): string
    {
        $sql = \ClientFence\Site::staffSql($this->di, (string) array_search($table, \ClientFence\Site::RECORDS, true), $alias ?? $table);

        return $sql === null ? '' : ' AND ' . $sql;
    }

    private function _getDateInterval($data): array
    {
        // ClientFence core patch: charts show every day from the first to the last, and the queries count the whole last day
        // (BETWEEN a day ended at its midnight); the default still shows the last month up to today.
        $time_from = strtotime('-1 month +1 day');
        $time_to = time();

        // ClientFence core patch: a date strtotime cannot read is refused, not a raw PHP error from date(); every chart uses this.
        if (!empty($data['date_from'])) {
            $time_from = strtotime(is_scalar($data['date_from']) ? (string) $data['date_from'] : '');
        }
        if (!empty($data['date_to'])) {
            $time_to = strtotime(is_scalar($data['date_to']) ? (string) $data['date_to'] : '');
        }
        if ($time_from === false || $time_to === false) {
            throw new \ClientFence\InformationException('Enter a valid date.');
        }

        return [$time_from, $time_to];
    }

    public function getTableStats($table, $data = [])
    {
        $allowedTables = ['client_order', 'client', 'invoice', 'support_ticket'];
        if (!in_array($table, $allowedTables, true)) {
            throw new \ClientFence\Exception('Invalid table name: :table', [':table' => $table]);
        }
        [$time_from, $time_to] = $this->_getDateInterval($data);

        $dbal = $this->di['dbal'];

        $query = "SELECT DATE_FORMAT(`created_at`, '%Y-%m-%d') AS `date`, COUNT(1) AS `count`
                FROM `$table`
                WHERE `created_at` BETWEEN :date_from AND :date_to" . $this->siteSql($table) . '
                GROUP BY `date`';

        $result = $dbal->executeQuery($query, [
            'date_from' => date('Y-m-d', $time_from),
            'date_to' => date('Y-m-d 23:59:59', $time_to),
        ]);

        $results = $result->fetchAllKeyValue();

        return $this->_genFlotArrayInt($results, $time_from, $time_to);
    }

    /**
     * @return array<int, array{0:int, 1:int}>
     */
    private function _genFlotArrayInt(array $results, int $time_from, int $time_to): array
    {
        $data = [];
        // Days, not timestamps: where clocks jump at midnight a day starts at 01:00.
        for ($day = strtotime(date('Y-m-d', $time_from)); date('Y-m-d', $day) <= date('Y-m-d', $time_to); $day = strtotime('+1 day', $day)) {
            $dom = date('Y-m-d', $day);
            $data[] = [$day * 1000, (int) ($results[$dom] ?? 0)];
        }

        return $data;
    }

    /**
     * @return array<int, array{0:int, 1:float}>
     */
    private function _genFlotArrayFloat(array $results, int $time_from, int $time_to): array
    {
        $data = [];
        // Days, not timestamps: where clocks jump at midnight a day starts at 01:00.
        for ($day = strtotime(date('Y-m-d', $time_from)); date('Y-m-d', $day) <= date('Y-m-d', $time_to); $day = strtotime('+1 day', $day)) {
            $dom = date('Y-m-d', $day);
            $data[] = [$day * 1000, round((float) ($results[$dom] ?? 0), 2)];
        }

        return $data;
    }
}
