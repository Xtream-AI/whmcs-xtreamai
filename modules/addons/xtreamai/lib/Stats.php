<?php

declare(strict_types=1);

namespace WhmcsXtreamAI;

use WHMCS\Database\Capsule;

final class Stats
{
    public const CACHE_KEY = 'stats_cache_v1';
    public const CLOSED_KEY = 'stats_closed_v1';
    public const CACHE_VERSION = 1;
    public const CACHE_TTL = 600;
    public const PARTIAL_TTL = 120;
    public const CLOSED_TTL = 86400;
    public const CACHE_MAX_BYTES = 60000;

    public static function report(?string $today = null, bool $force = false): array
    {
        $today = self::normalizeDay($today);

        if (!$force) {
            $cached = self::readCache($today);
            if ($cached !== null) {
                return $cached;
            }
        }

        $lockState = self::acquireLock();
        if ($lockState === 'busy') {
            $dayCache = self::readDayCache($today);
            if ($dayCache !== null) {
                return $dayCache;
            }

            return self::busyReport($today);
        }

        try {
            $report = self::calculate($today);
            $report['partial'] = !empty($report['errors']);
            self::writeCache($report);

            return $report;
        } finally {
            if ($lockState === 'acquired') {
                self::releaseLock();
            }
        }
    }

    public static function activeCounts(?string $today = null): ?array
    {
        $today = self::normalizeDay($today);

        $cached = self::readCache($today);
        if ($cached !== null && isset($cached['services']) && is_array($cached['services'])) {
            return self::activeCountsPayload($cached['services']);
        }

        $queries = self::queries($today);
        try {
            $services = self::servicesBlock(self::fetch($queries['services']));
        } catch (\Throwable $e) {
            return null;
        }

        return self::activeCountsPayload($services);
    }

    public static function viewState(?string $today = null): array
    {
        $today = self::normalizeDay($today);

        $fresh = self::readCache($today);
        if ($fresh !== null) {
            return array('state' => 'fresh', 'report' => $fresh);
        }

        $stale = self::readDayCache($today);
        if ($stale !== null) {
            return array('state' => 'stale', 'report' => $stale);
        }

        return array('state' => 'none', 'report' => null);
    }

    public static function calculate(string $today): array
    {
        $today = self::normalizeDay($today);
        $queries = self::queries($today);
        $errors = array();

        $services = null;
        try {
            $services = self::servicesBlock(self::fetch($queries['services']));
        } catch (\Throwable $e) {
            $errors[] = 'services';
        }

        $expiring = null;
        try {
            $expiring = self::expiringBlock(self::fetch($queries['expiring']));
        } catch (\Throwable $e) {
            $errors[] = 'expiring';
        }

        $months = self::months($today);
        $currentMonth = $months[count($months) - 1];

        $new = null;
        try {
            $new = self::fillSeries($months, self::fetch($queries['new']));
        } catch (\Throwable $e) {
            $errors[] = 'new';
        }

        $endedSupported = true;
        $ended = null;
        try {
            $endedSupported = self::hasTerminationDate();
        } catch (\Throwable $e) {
            $errors[] = 'ended';
        }

        if ($endedSupported && !in_array('ended', $errors, true)) {
            try {
                $ended = self::fillSeries($months, self::fetch($queries['ended']));
            } catch (\Throwable $e) {
                $errors[] = 'ended';
            }
        }

        $products = null;
        try {
            $products = self::productsBlock(
                self::fetch($queries['products_top']),
                self::fetch($queries['products_other'])
            );
        } catch (\Throwable $e) {
            $errors[] = 'products';
        }

        $renewals = null;
        $income = null;
        $closed = self::readClosedCache($currentMonth);
        if ($closed !== null) {
            $closedRenewals = $closed['renewals'];
            $closedByProduct = $closed['by_product'];
            $closedCurrencies = $closed['currencies'];
            $closedOk = true;
        } else {
            try {
                $closedBlock = self::closedBlock(self::fetch($queries['invoice_closed']));
                self::writeClosedCache($currentMonth, $closedBlock);
                $closedRenewals = $closedBlock['renewals'];
                $closedByProduct = $closedBlock['by_product'];
                $closedCurrencies = $closedBlock['currencies'];
                $closedOk = true;
            } catch (\Throwable $e) {
                $closedRenewals = array();
                $closedByProduct = array();
                $closedCurrencies = array();
                $closedOk = false;
                $errors[] = 'renewals';
                $errors[] = 'income';
            }
        }

        if ($closedOk) {
            try {
                $recent = self::recentBlock(
                    $months,
                    $currentMonth,
                    $closedRenewals,
                    $closedByProduct,
                    $closedCurrencies,
                    self::fetch($queries['invoice_recent'])
                );
                $renewals = $recent['renewals'];
                $income = $recent['income'];
            } catch (\Throwable $e) {
                $errors[] = 'renewals';
                $errors[] = 'income';
            }
        }

        $attentionMissing = null;
        try {
            $total = (int) self::rowValue(self::firstRow(self::fetch($queries['attention_missing_count'])), 'total', 0);
            $attentionMissing = array(
                'total' => $total,
                'rows' => self::attentionRows(self::fetch($queries['attention_missing'])),
            );
        } catch (\Throwable $e) {
            $errors[] = 'attention_missing';
        }

        $attentionExpired = null;
        try {
            $total = (int) self::rowValue(self::firstRow(self::fetch($queries['attention_expired_count'])), 'total', 0);
            $attentionExpired = array(
                'total' => $total,
                'rows' => self::attentionRows(self::fetch($queries['attention_expired'])),
            );
        } catch (\Throwable $e) {
            $errors[] = 'attention_expired';
        }

        $empty = $services !== null && (int) $services['total'] === 0;
        $errors = array_values(array_unique($errors));

        return array(
            'v' => self::CACHE_VERSION,
            'at' => time(),
            'day' => $today,
            'partial' => count($errors) > 0,
            'empty' => $empty,
            'services' => $services,
            'expiring' => $expiring,
            'monthly' => array(
                'months' => $months,
                'new' => $new,
                'renewals' => $renewals,
                'ended' => $ended,
                'ended_supported' => $endedSupported,
            ),
            'products' => $products,
            'income' => $income,
            'attention' => array(
                'missing' => $attentionMissing,
                'expired' => $attentionExpired,
            ),
            'errors' => $errors,
        );
    }

    public static function queries(string $today): array
    {
        $today = self::normalizeDay($today);
        $months = self::months($today);
        $range = self::monthRange($months);
        $closedStart = $range[0];
        $monthStart = $months[count($months) - 1] . '-01 00:00:00';
        $monthEnd = $range[1];
        $thirty = self::thirtyDayRange($today);
        $thirtyStart = $thirty[0];
        $thirtyEnd = $thirty[1];
        $recentStart = strcmp($monthStart, $thirtyStart) <= 0 ? $monthStart : $thirtyStart;
        $next7 = self::addDays($today, 7);
        $next30 = self::addDays($today, 30);
        $utcToday = gmdate('Y-m-d');

        $hint = "SELECT /*+ MAX_EXECUTION_TIME(20000) */ ";
        $type = self::typeExpression('p');
        $typeOther = self::typeExpression('p2');

        $services = $hint . "h.domainstatus AS status, " . $type . " AS account_type, COUNT(*) AS total"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " GROUP BY h.domainstatus, " . $type;

        $expiring = $hint . "COALESCE(SUM(CASE WHEN h.nextduedate < ? THEN 1 ELSE 0 END), 0) AS overdue,"
            . " COALESCE(SUM(CASE WHEN h.nextduedate = ? THEN 1 ELSE 0 END), 0) AS today,"
            . " COALESCE(SUM(CASE WHEN h.nextduedate > ? AND h.nextduedate <= ? THEN 1 ELSE 0 END), 0) AS next7,"
            . " COALESCE(SUM(CASE WHEN h.nextduedate > ? AND h.nextduedate <= ? THEN 1 ELSE 0 END), 0) AS next30"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " AND h.domainstatus = 'Active'"
            . " AND h.nextduedate IS NOT NULL"
            . " AND h.nextduedate >= '1970-01-02'"
            . " AND LOWER(REPLACE(REPLACE(REPLACE(COALESCE(h.billingcycle, ''), ' ', ''), '-', ''), '_', '')) NOT IN ('free', 'freeaccount', 'onetime')";

        $new = $hint . "DATE_FORMAT(h.regdate, '%Y-%m') AS month, COUNT(*) AS total"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " AND h.regdate >= ? AND h.regdate < ?"
            . " AND COALESCE(h.domainstatus, '') NOT IN ('Pending', 'Fraud')"
            . " GROUP BY DATE_FORMAT(h.regdate, '%Y-%m')";

        $ended = $hint . "DATE_FORMAT(h.termination_date, '%Y-%m') AS month, COUNT(*) AS total"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " AND h.domainstatus IN ('Terminated', 'Cancelled')"
            . " AND h.termination_date IS NOT NULL"
            . " AND h.termination_date >= ? AND h.termination_date < ?"
            . " GROUP BY DATE_FORMAT(h.termination_date, '%Y-%m')";

        $productsTop = $hint . "p.id AS product_id, p.name AS product_name, " . $type . " AS account_type,"
            . " COALESCE(SUM(CASE WHEN h.domainstatus = 'Active' THEN 1 ELSE 0 END), 0) AS active_count,"
            . " COALESCE(SUM(CASE WHEN h.domainstatus = 'Suspended' THEN 1 ELSE 0 END), 0) AS suspended_count"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " GROUP BY p.id, p.name, " . $type
            . " ORDER BY active_count DESC, p.name ASC, p.id ASC"
            . " LIMIT 15";

        $topSubquery = $hint . "p2.id AS id"
            . " FROM tblhosting h2 INNER JOIN tblproducts p2 ON p2.id = h2.packageid"
            . " WHERE p2.servertype = 'xtreamai'"
            . " GROUP BY p2.id, p2.name, " . $typeOther
            . " ORDER BY SUM(CASE WHEN h2.domainstatus = 'Active' THEN 1 ELSE 0 END) DESC, p2.name ASC, p2.id ASC"
            . " LIMIT 15";

        $productsOther = $hint . "p.id AS product_id, p.name AS product_name, " . $type . " AS account_type,"
            . " COALESCE(SUM(CASE WHEN h.domainstatus = 'Active' THEN 1 ELSE 0 END), 0) AS active_count,"
            . " COALESCE(SUM(CASE WHEN h.domainstatus = 'Suspended' THEN 1 ELSE 0 END), 0) AS suspended_count"
            . " FROM tblhosting h INNER JOIN tblproducts p ON p.id = h.packageid"
            . " WHERE p.servertype = 'xtreamai'"
            . " AND p.id NOT IN (SELECT top_products.id FROM (" . $topSubquery . ") top_products)"
            . " GROUP BY p.id, p.name, " . $type;

        $invoiceFrom = " FROM tblinvoices inv"
            . " STRAIGHT_JOIN tblinvoiceitems i ON i.invoiceid = inv.id"
            . " STRAIGHT_JOIN tblhosting h ON h.id = i.relid"
            . " STRAIGHT_JOIN tblproducts p ON p.id = h.packageid"
            . " LEFT JOIN tblorders o ON o.id = h.orderid"
            . " LEFT JOIN tblclients c ON c.id = h.userid"
            . " LEFT JOIN tblcurrencies cur ON cur.id = c.currency"
            . " WHERE p.servertype = 'xtreamai'"
            . " AND i.type IN ('Hosting', 'PromoHosting')"
            . " AND inv.status = 'Paid'"
            . " AND inv.datepaid IS NOT NULL";

        $invoiceClosed = $hint . "DATE_FORMAT(inv.datepaid, '%Y-%m') AS month,"
            . " p.id AS product_id, COALESCE(cur.code, '') AS currency,"
            . " COALESCE(SUM(i.amount), 0) AS total_amount,"
            . " COALESCE(SUM(CASE WHEN i.type = 'Hosting' AND (o.invoiceid IS NULL OR o.invoiceid = 0 OR o.invoiceid <> inv.id) THEN 1 ELSE 0 END), 0) AS total_renewals"
            . $invoiceFrom
            . " AND inv.datepaid >= ? AND inv.datepaid < ?"
            . " GROUP BY DATE_FORMAT(inv.datepaid, '%Y-%m'), p.id, COALESCE(cur.code, '')"
            . " ORDER BY p.id ASC, currency ASC";

        $invoiceRecent = $hint . "DATE_FORMAT(inv.datepaid, '%Y-%m') AS month,"
            . " p.id AS product_id, COALESCE(cur.code, '') AS currency,"
            . " COALESCE(SUM(i.amount), 0) AS total_amount,"
            . " COALESCE(SUM(CASE WHEN inv.datepaid >= ? AND inv.datepaid < ? THEN i.amount ELSE 0 END), 0) AS total_thirty,"
            . " COALESCE(SUM(CASE WHEN inv.datepaid >= ? AND inv.datepaid < ? THEN i.amount ELSE 0 END), 0) AS total_month,"
            . " COALESCE(SUM(CASE WHEN i.type = 'Hosting' AND (o.invoiceid IS NULL OR o.invoiceid = 0 OR o.invoiceid <> inv.id) THEN 1 ELSE 0 END), 0) AS total_renewals"
            . $invoiceFrom
            . " AND inv.datepaid >= ? AND inv.datepaid < ?"
            . " GROUP BY DATE_FORMAT(inv.datepaid, '%Y-%m'), p.id, COALESCE(cur.code, '')"
            . " ORDER BY p.id ASC, currency ASC";

        $missingWhere = " WHERE p.servertype = 'xtreamai'"
            . " AND h.domainstatus = 'Active'"
            . " AND LOWER(TRIM(COALESCE(p.configoption5, ''))) <> 'topup'"
            . " AND (s.service_id IS NULL OR TRIM(COALESCE(s.panel_account_id, '')) = '')";

        $missingCount = $hint . "COUNT(*) AS total FROM tblhosting h"
            . " INNER JOIN tblproducts p ON p.id = h.packageid"
            . " LEFT JOIN mod_xtreamai_services s ON s.service_id = h.id"
            . $missingWhere;

        $missingRows = $hint . "h.id AS service_id, h.userid AS user_id, p.name AS product_name,"
            . " " . $type . " AS account_type,"
            . " COALESCE(h.username, '') AS username,"
            . " COALESCE(DATE_FORMAT(h.regdate, '%Y-%m-%d'), '') AS date_value"
            . " FROM tblhosting h"
            . " INNER JOIN tblproducts p ON p.id = h.packageid"
            . " LEFT JOIN mod_xtreamai_services s ON s.service_id = h.id"
            . $missingWhere
            . " ORDER BY h.id ASC"
            . " LIMIT 25";

        $expiredWhere = " WHERE p.servertype = 'xtreamai'"
            . " AND h.domainstatus = 'Active'"
            . " AND LOWER(TRIM(COALESCE(p.configoption5, ''))) NOT IN ('reseller', 'topup')"
            . " AND s.expires_at IS NOT NULL"
            . " AND LEFT(s.expires_at, 10) REGEXP '^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]$'"
            . " AND LEFT(s.expires_at, 10) < ?";

        $expiredCount = $hint . "COUNT(*) AS total FROM tblhosting h"
            . " INNER JOIN tblproducts p ON p.id = h.packageid"
            . " INNER JOIN mod_xtreamai_services s ON s.service_id = h.id"
            . $expiredWhere;

        $expiredRows = $hint . "h.id AS service_id, h.userid AS user_id, p.name AS product_name,"
            . " " . $type . " AS account_type,"
            . " COALESCE(NULLIF(s.username, ''), NULLIF(h.username, ''), '') AS username,"
            . " LEFT(s.expires_at, 10) AS date_value"
            . " FROM tblhosting h"
            . " INNER JOIN tblproducts p ON p.id = h.packageid"
            . " INNER JOIN mod_xtreamai_services s ON s.service_id = h.id"
            . $expiredWhere
            . " ORDER BY s.expires_at ASC, h.id ASC"
            . " LIMIT 25";

        return array(
            'services' => array('sql' => $services, 'bindings' => array()),
            'expiring' => array('sql' => $expiring, 'bindings' => array($today, $today, $today, $next7, $today, $next30)),
            'new' => array('sql' => $new, 'bindings' => array($closedStart, $monthEnd)),
            'ended' => array('sql' => $ended, 'bindings' => array($closedStart, $monthEnd)),
            'products_top' => array('sql' => $productsTop, 'bindings' => array()),
            'products_other' => array('sql' => $productsOther, 'bindings' => array()),
            'invoice_closed' => array('sql' => $invoiceClosed, 'bindings' => array($closedStart, $monthStart)),
            'invoice_recent' => array('sql' => $invoiceRecent, 'bindings' => array($thirtyStart, $thirtyEnd, $monthStart, $monthEnd, $recentStart, $thirtyEnd)),
            'attention_missing_count' => array('sql' => $missingCount, 'bindings' => array()),
            'attention_missing' => array('sql' => $missingRows, 'bindings' => array()),
            'attention_expired_count' => array('sql' => $expiredCount, 'bindings' => array($utcToday)),
            'attention_expired' => array('sql' => $expiredRows, 'bindings' => array($utcToday)),
        );
    }

    public static function months(string $today): array
    {
        $today = self::normalizeDay($today);
        $year = (int) substr($today, 0, 4);
        $month = (int) substr($today, 5, 2);
        $out = array();

        for ($i = 11; $i >= 0; $i--) {
            $m = $month - $i;
            $y = $year;
            while ($m <= 0) {
                $m += 12;
                $y--;
            }
            $out[] = sprintf('%04d-%02d', $y, $m);
        }

        return $out;
    }

    public static function hasTerminationDate(): bool
    {
        return (bool) Capsule::schema()->hasColumn('tblhosting', 'termination_date');
    }

    public static function lockName(): string
    {
        $database = '';
        try {
            $connection = Capsule::connection();
            if (is_object($connection) && method_exists($connection, 'getDatabaseName')) {
                $database = (string) $connection->getDatabaseName();
            }
        } catch (\Throwable $e) {
            $database = '';
        }

        return 'xtreamai_stats_' . substr(hash('sha1', $database), 0, 16);
    }

    private static function activeCountsPayload(array $services): array
    {
        return array(
            'total' => (int) $services['total'],
            'status' => $services['status'],
            'active' => $services['active'],
            'services' => $services,
            'lines' => (int) $services['active']['lines'],
            'sub_resellers' => (int) $services['active']['sub_resellers'],
            'top_ups' => (int) $services['active']['top_ups'],
        );
    }

    private static function servicesBlock(array $rows): array
    {
        $status = array(
            'Active' => 0,
            'Suspended' => 0,
            'Pending' => 0,
            'Terminated' => 0,
            'Cancelled' => 0,
            'Other' => 0,
        );
        $active = array('lines' => 0, 'sub_resellers' => 0, 'top_ups' => 0);
        $total = 0;
        $known = array(
            'active' => 'Active',
            'suspended' => 'Suspended',
            'pending' => 'Pending',
            'terminated' => 'Terminated',
            'cancelled' => 'Cancelled',
        );

        foreach ($rows as $row) {
            $count = (int) self::rowValue($row, 'total', 0);
            $total += $count;
            $rawStatus = strtolower(trim((string) self::rowValue($row, 'status', '')));
            $bucket = isset($known[$rawStatus]) ? $known[$rawStatus] : 'Other';
            $status[$bucket] += $count;

            if ($bucket === 'Active') {
                $type = strtolower(trim((string) self::rowValue($row, 'account_type', 'line')));
                if ($type === 'reseller') {
                    $active['sub_resellers'] += $count;
                } elseif ($type === 'topup') {
                    $active['top_ups'] += $count;
                } else {
                    $active['lines'] += $count;
                }
            }
        }

        return array('total' => $total, 'status' => $status, 'active' => $active);
    }

    private static function expiringBlock(array $rows): array
    {
        $row = self::firstRow($rows);

        return array(
            'overdue' => (int) self::rowValue($row, 'overdue', 0),
            'today' => (int) self::rowValue($row, 'today', 0),
            'next7' => (int) self::rowValue($row, 'next7', 0),
            'next30' => (int) self::rowValue($row, 'next30', 0),
        );
    }

    private static function fillSeries(array $months, array $rows): array
    {
        $map = array();
        foreach ($rows as $row) {
            $month = (string) self::rowValue($row, 'month', '');
            if ($month !== '') {
                $map[$month] = (int) self::rowValue($row, 'total', 0);
            }
        }

        $out = array();
        foreach ($months as $month) {
            $out[] = isset($map[$month]) ? $map[$month] : 0;
        }

        return $out;
    }

    private static function productsBlock(array $topRows, array $otherRows): array
    {
        $rows = array();
        foreach ($topRows as $row) {
            $rows[] = array(
                'product_id' => (int) self::rowValue($row, 'product_id', 0),
                'name' => (string) self::rowValue($row, 'product_name', ''),
                'type' => self::normalizeType((string) self::rowValue($row, 'account_type', 'line')),
                'active' => (int) self::rowValue($row, 'active_count', 0),
                'suspended' => (int) self::rowValue($row, 'suspended_count', 0),
            );
        }

        $other = null;
        if (count($otherRows) > 0) {
            $active = 0;
            $suspended = 0;
            foreach ($otherRows as $row) {
                $active += (int) self::rowValue($row, 'active_count', 0);
                $suspended += (int) self::rowValue($row, 'suspended_count', 0);
            }
            $other = array(
                'name' => 'Other products',
                'type' => 'other',
                'active' => $active,
                'suspended' => $suspended,
            );
        }

        return array('rows' => $rows, 'other' => $other);
    }

    private static function closedBlock(array $rows): array
    {
        $renewals = array();
        $byProduct = array();
        $currencies = array();

        foreach ($rows as $row) {
            $month = (string) self::rowValue($row, 'month', '');
            if ($month === '') {
                continue;
            }
            $productId = (int) self::rowValue($row, 'product_id', 0);
            $code = trim((string) self::rowValue($row, 'currency', ''));
            $amount = (float) self::rowValue($row, 'total_amount', 0);
            $renewalCount = (int) self::rowValue($row, 'total_renewals', 0);

            if (!isset($renewals[$month])) {
                $renewals[$month] = 0;
            }
            $renewals[$month] += $renewalCount;

            if (!isset($byProduct[$productId])) {
                $byProduct[$productId] = array();
            }
            if (!isset($byProduct[$productId][$code])) {
                $byProduct[$productId][$code] = 0.0;
            }
            $byProduct[$productId][$code] += $amount;

            if (!isset($currencies[$code])) {
                $currencies[$code] = 0.0;
            }
            $currencies[$code] += $amount;
        }

        return array('renewals' => $renewals, 'by_product' => $byProduct, 'currencies' => $currencies);
    }

    private static function recentBlock(
        array $months,
        string $currentMonth,
        array $closedRenewals,
        array $closedByProduct,
        array $closedCurrencies,
        array $rows
    ): array {
        $byProduct = array();
        $currencies = array();

        foreach ($closedByProduct as $productId => $codes) {
            if (!is_array($codes)) {
                continue;
            }
            $pid = (int) $productId;
            $byProduct[$pid] = array();
            foreach ($codes as $code => $amount) {
                $byProduct[$pid][(string) $code] = array('thirty' => 0.0, 'twelve' => (float) $amount);
            }
        }
        foreach ($closedCurrencies as $code => $amount) {
            $currencies[(string) $code] = array('thirty' => 0.0, 'twelve' => (float) $amount);
        }

        $currentRenewals = 0;
        foreach ($rows as $row) {
            $month = (string) self::rowValue($row, 'month', '');
            $productId = (int) self::rowValue($row, 'product_id', 0);
            $code = trim((string) self::rowValue($row, 'currency', ''));
            $thirty = (float) self::rowValue($row, 'total_thirty', 0);
            $monthAmount = (float) self::rowValue($row, 'total_month', 0);
            $renewalCount = (int) self::rowValue($row, 'total_renewals', 0);

            if ($month === $currentMonth) {
                $currentRenewals += $renewalCount;
            }

            if (!isset($byProduct[$productId])) {
                $byProduct[$productId] = array();
            }
            if (!isset($byProduct[$productId][$code])) {
                $byProduct[$productId][$code] = array('thirty' => 0.0, 'twelve' => 0.0);
            }
            $byProduct[$productId][$code]['thirty'] = round($byProduct[$productId][$code]['thirty'] + $thirty, 2);
            $byProduct[$productId][$code]['twelve'] = round($byProduct[$productId][$code]['twelve'] + $monthAmount, 2);

            if (!isset($currencies[$code])) {
                $currencies[$code] = array('thirty' => 0.0, 'twelve' => 0.0);
            }
            $currencies[$code]['thirty'] = round($currencies[$code]['thirty'] + $thirty, 2);
            $currencies[$code]['twelve'] = round($currencies[$code]['twelve'] + $monthAmount, 2);
        }

        foreach ($byProduct as $productId => $codes) {
            foreach ($codes as $code => $values) {
                $byProduct[$productId][$code]['thirty'] = round((float) $values['thirty'], 2);
                $byProduct[$productId][$code]['twelve'] = round((float) $values['twelve'], 2);
            }
        }
        foreach ($currencies as $code => $values) {
            $currencies[$code]['thirty'] = round((float) $values['thirty'], 2);
            $currencies[$code]['twelve'] = round((float) $values['twelve'], 2);
        }
        ksort($byProduct);
        ksort($currencies);

        $renewals = array();
        $last = count($months) - 1;
        foreach ($months as $index => $month) {
            if ($index === $last) {
                $renewals[] = $currentRenewals;
            } else {
                $renewals[] = isset($closedRenewals[$month]) ? (int) $closedRenewals[$month] : 0;
            }
        }

        return array(
            'renewals' => $renewals,
            'income' => array('by_product' => $byProduct, 'currencies' => $currencies),
        );
    }

    private static function attentionRows(array $rows): array
    {
        $out = array();
        foreach ($rows as $row) {
            $out[] = array(
                'service_id' => (int) self::rowValue($row, 'service_id', 0),
                'user_id' => (int) self::rowValue($row, 'user_id', 0),
                'product_name' => (string) self::rowValue($row, 'product_name', ''),
                'account_type' => self::normalizeType((string) self::rowValue($row, 'account_type', 'line')),
                'username' => (string) self::rowValue($row, 'username', ''),
                'date' => (string) self::rowValue($row, 'date_value', ''),
            );
        }

        return $out;
    }

    private static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        if ($type === 'reseller' || $type === 'topup') {
            return $type;
        }

        return 'line';
    }

    private static function typeExpression(string $alias): string
    {
        return "CASE WHEN LOWER(TRIM(COALESCE(" . $alias . ".configoption5, ''))) = 'reseller' THEN 'reseller'"
            . " WHEN LOWER(TRIM(COALESCE(" . $alias . ".configoption5, ''))) = 'topup' THEN 'topup'"
            . " ELSE 'line' END";
    }

    private static function firstRow(array $rows)
    {
        return count($rows) > 0 ? $rows[0] : null;
    }

    private static function rowValue($row, string $key, $default = null)
    {
        if (is_object($row)) {
            return isset($row->{$key}) ? $row->{$key} : $default;
        }
        if (is_array($row)) {
            return array_key_exists($key, $row) ? $row[$key] : $default;
        }

        return $default;
    }

    private static function fetch(array $query): array
    {
        $rows = Capsule::connection()->select($query['sql'], $query['bindings']);
        if (is_array($rows)) {
            return $rows;
        }
        if (is_object($rows) && method_exists($rows, 'all')) {
            $all = $rows->all();

            return is_array($all) ? $all : array();
        }

        return array();
    }

    private static function readCache(string $today): ?array
    {
        return self::readDayCacheData($today, true);
    }

    private static function readDayCache(string $today): ?array
    {
        return self::readDayCacheData($today, false);
    }

    private static function readDayCacheData(string $today, bool $enforceTtl): ?array
    {
        try {
            $raw = Settings::get(self::CACHE_KEY, '');
        } catch (\Throwable $e) {
            return null;
        }

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (!isset($data['v'], $data['at'], $data['day'])) {
            return null;
        }
        if ((int) $data['v'] !== self::CACHE_VERSION) {
            return null;
        }
        if ((string) $data['day'] !== $today) {
            return null;
        }

        $at = (int) $data['at'];
        $now = time();
        if ($at > $now) {
            return null;
        }
        if ($enforceTtl) {
            $ttl = !empty($data['partial']) ? self::PARTIAL_TTL : self::CACHE_TTL;
            if (($now - $at) > $ttl) {
                return null;
            }
        }

        return $data;
    }

    private static function writeCache(array $report): void
    {
        $json = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || strlen($json) > self::CACHE_MAX_BYTES) {
            return;
        }

        try {
            Settings::set(self::CACHE_KEY, $json);
        } catch (\Throwable $e) {
        }
    }

    private static function readClosedCache(string $month): ?array
    {
        try {
            $raw = Settings::get(self::CLOSED_KEY, '');
        } catch (\Throwable $e) {
            return null;
        }

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (!isset($data['v'], $data['at'], $data['month'], $data['renewals'], $data['by_product'], $data['currencies'])) {
            return null;
        }
        if ((int) $data['v'] !== self::CACHE_VERSION || (string) $data['month'] !== $month) {
            return null;
        }

        $at = (int) $data['at'];
        $now = time();
        if ($at > $now || ($now - $at) > self::CLOSED_TTL) {
            return null;
        }
        if (!is_array($data['renewals']) || !is_array($data['by_product']) || !is_array($data['currencies'])) {
            return null;
        }

        return $data;
    }

    private static function writeClosedCache(string $month, array $closed): void
    {
        $data = array(
            'v' => self::CACHE_VERSION,
            'month' => $month,
            'at' => time(),
            'renewals' => $closed['renewals'],
            'by_product' => $closed['by_product'],
            'currencies' => $closed['currencies'],
        );
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || strlen($json) > self::CACHE_MAX_BYTES) {
            return;
        }

        try {
            Settings::set(self::CLOSED_KEY, $json);
        } catch (\Throwable $e) {
        }
    }

    private static function acquireLock(): string
    {
        try {
            $rows = Capsule::connection()->select(
                "SELECT /*+ MAX_EXECUTION_TIME(20000) */ GET_LOCK(?, 0) AS lock_result",
                array(self::lockName())
            );
        } catch (\Throwable $e) {
            return 'unlocked';
        }

        if (!is_array($rows) || count($rows) === 0) {
            return 'unlocked';
        }

        $value = self::rowValue($rows[0], 'lock_result', null);
        if ($value === null || $value === false || $value === '') {
            if (is_object($rows[0])) {
                $vars = get_object_vars($rows[0]);
                if (count($vars) > 0) {
                    $value = reset($vars);
                }
            } elseif (is_array($rows[0]) && count($rows[0]) > 0) {
                $value = reset($rows[0]);
            }
        }
        if ($value === null || $value === false || $value === '') {
            return 'unlocked';
        }

        $int = (int) $value;
        if ($int === 1) {
            return 'acquired';
        }
        if ($int === 0) {
            return 'busy';
        }

        return 'unlocked';
    }

    private static function releaseLock(): void
    {
        try {
            Capsule::connection()->select(
                "SELECT /*+ MAX_EXECUTION_TIME(20000) */ RELEASE_LOCK(?) AS released",
                array(self::lockName())
            );
        } catch (\Throwable $e) {
        }
    }

    private static function busyReport(string $today): array
    {
        return array(
            'v' => self::CACHE_VERSION,
            'at' => time(),
            'day' => $today,
            'partial' => true,
            'busy' => true,
            'empty' => false,
            'services' => null,
            'expiring' => null,
            'monthly' => array(
                'months' => self::months($today),
                'new' => null,
                'renewals' => null,
                'ended' => null,
                'ended_supported' => true,
            ),
            'products' => null,
            'income' => null,
            'attention' => array('missing' => null, 'expired' => null),
            'errors' => array('busy'),
        );
    }

    private static function normalizeDay(?string $today): string
    {
        if ($today === null || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $today) !== 1) {
            return date('Y-m-d');
        }

        return $today;
    }

    private static function monthRange(array $months): array
    {
        $first = $months[0] . '-01 00:00:00';
        $last = $months[count($months) - 1];
        $year = (int) substr($last, 0, 4);
        $month = (int) substr($last, 5, 2) + 1;
        if ($month > 12) {
            $month = 1;
            $year++;
        }

        return array($first, sprintf('%04d-%02d-01 00:00:00', $year, $month));
    }

    private static function thirtyDayRange(string $today): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($date === false) {
            return array(date('Y-m-d 00:00:00', strtotime($today . ' -29 days')), date('Y-m-d 00:00:00', strtotime($today . ' +1 day')));
        }

        return array(
            $date->modify('-29 days')->format('Y-m-d 00:00:00'),
            $date->modify('+1 day')->format('Y-m-d 00:00:00'),
        );
    }

    private static function addDays(string $today, int $days): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($date === false) {
            return date('Y-m-d', strtotime($today . ' +' . $days . ' days'));
        }

        return $date->modify('+' . $days . ' days')->format('Y-m-d');
    }
}
