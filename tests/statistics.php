<?php

namespace WHMCS\Database {
    final class FakeConnection
    {
        public function getDatabaseName()
        {
            return Capsule::$databaseName;
        }

        public function select($sql, array $bindings = array())
        {
            $query = array('sql' => (string) $sql, 'bindings' => $bindings);
            Capsule::$queries[] = $query;
            if (!empty($GLOBALS['xt_require_session_closed']) && session_status() === PHP_SESSION_ACTIVE && strpos((string) $sql, 'MAX_EXECUTION_TIME') !== false) {
                throw new \RuntimeException('Session still open during query');
            }
            $block = Capsule::classify((string) $sql);
            if (!empty(Capsule::$fail[$block])) {
                throw new \RuntimeException('Query failed: ' . $block);
            }

            return isset(Capsule::$results[$block]) ? Capsule::$results[$block] : array();
        }
    }

    final class FakeSchema
    {
        public function hasColumn($table, $column)
        {
            Capsule::$schemaCalls[] = array((string) $table, (string) $column);
            if (Capsule::$failSchema) {
                throw new \RuntimeException('Schema unavailable');
            }

            return Capsule::$hasTerminationDate;
        }
    }

    final class Capsule
    {
        public static $queries = array();
        public static $results = array();
        public static $fail = array();
        public static $failSchema = false;
        public static $hasTerminationDate = true;
        public static $schemaCalls = array();
        public static $databaseName = 'whmcs_test';

        public static function connection()
        {
            return new FakeConnection();
        }

        public static function schema()
        {
            return new FakeSchema();
        }

        public static function reset()
        {
            self::$queries = array();
            self::$results = array();
            self::$fail = array();
            self::$failSchema = false;
            self::$hasTerminationDate = true;
            self::$schemaCalls = array();
            self::$databaseName = 'whmcs_test';
        }

        public static function classify($sql)
        {
            if (stripos($sql, 'GET_LOCK') !== false) {
                return 'lock_acquire';
            }
            if (stripos($sql, 'RELEASE_LOCK') !== false) {
                return 'lock_release';
            }
            if (strpos($sql, 'mod_xtreamai_services') !== false) {
                if (strpos($sql, 'COUNT(*) AS total') !== false) {
                    return strpos($sql, 'REGEXP') !== false
                        ? 'attention_expired_count'
                        : 'attention_missing_count';
                }

                return strpos($sql, 'REGEXP') !== false
                    ? 'attention_expired'
                    : 'attention_missing';
            }
            if (strpos($sql, 'tblcurrencies') !== false) {
                return strpos($sql, 'total_thirty') !== false ? 'invoice_recent' : 'invoice_closed';
            }
            if (strpos($sql, 'termination_date') !== false) {
                return 'ended';
            }
            if (strpos($sql, 'regdate') !== false) {
                return 'new';
            }
            if (strpos($sql, 'nextduedate') !== false) {
                return 'expiring';
            }
            if (strpos($sql, 'top_products') !== false) {
                return 'products_other';
            }
            if (strpos($sql, 'LIMIT 15') !== false) {
                return 'products_top';
            }
            if (strpos($sql, 'h.domainstatus AS status') !== false) {
                return 'services';
            }

            return 'other';
        }
    }
}

namespace WhmcsXtreamAI {
    final class Settings
    {
        public static $values = array();
        public static $sets = array();

        public static function ensureTables()
        {
        }

        public static function get($key, $default = null)
        {
            return array_key_exists((string) $key, self::$values) ? self::$values[(string) $key] : $default;
        }

        public static function set($key, $value)
        {
            self::$sets[] = array((string) $key, (string) $value);
            self::$values[(string) $key] = (string) $value;
        }

        public static function credentialDefaults()
        {
            return array(
                'username_auto' => '1',
                'username_prefix' => '',
                'username_length' => '8',
                'username_type' => 'numeric',
                'password_auto' => '1',
                'password_length' => '10',
                'password_type' => 'numeric',
                'reseller_notes' => 'WHMCS:{service_id}',
                'notes_enabled' => '1',
            );
        }

        public static function credentialSettings()
        {
            return self::credentialDefaults();
        }

        public static function sanitizeCredential($key, $value)
        {
            return (string) $value;
        }
    }

    final class PanelStore
    {
        public static $panels = array();

        public static function all()
        {
            return self::$panels;
        }

        public static function allActive()
        {
            return self::$panels;
        }

        public static function find($id)
        {
            foreach (self::$panels as $panel) {
                if ((int) $panel->id === (int) $id) {
                    return $panel;
                }
            }

            return null;
        }

        public static function firstActive()
        {
            return self::$panels ? self::$panels[0] : null;
        }
    }

    final class PanelApi
    {
        public static $calls = array();

        private static function record($name, $args)
        {
            self::$calls[] = array('name' => $name, 'args' => $args);
        }

        public static function credits($panelId)
        {
            self::record('credits', array($panelId));

            return '25.00';
        }

        public static function resellersPage($panelId, $cursor = null)
        {
            self::record('resellersPage', array($panelId, $cursor));

            return array('items' => array(), 'next_cursor' => null);
        }

        public static function linesPage($panelId, $cursor = null)
        {
            self::record('linesPage', array($panelId, $cursor));

            return array('items' => array(), 'next_cursor' => null);
        }

        public static function keyType($panelId)
        {
            self::record('keyType', array($panelId));

            return 'admin';
        }
    }
}

namespace {
    define('WHMCS', true);

    $GLOBALS['passed'] = 0;
    $GLOBALS['failed'] = 0;
    $GLOBALS['xt_permission_mode'] = 'false';
    $GLOBALS['xt_permission_checks'] = array();
    $GLOBALS['xt_token_valid'] = true;

    function section($label)
    {
        echo "\n== " . $label . " ==\n";
    }

    function ok($label, $condition, $detail = '')
    {
        if ($condition) {
            $GLOBALS['passed']++;
            echo "PASS  " . $label . "\n";

            return;
        }

        $GLOBALS['failed']++;
        echo "FAIL  " . $label . ($detail === '' ? '' : ' -> ' . $detail) . "\n";
    }

    function same($label, $expected, $actual)
    {
        ok(
            $label,
            $expected === $actual,
            'expected ' . json_encode($expected) . ', got ' . json_encode($actual)
        );
    }

    function generate_token($type = '')
    {
        return '<input type="hidden" name="token" value="test-token">';
    }

    function check_token($namespace)
    {
        if (empty($GLOBALS['xt_token_valid'])) {
            throw new \RuntimeException('Invalid security token');
        }

        return true;
    }

    function row($values)
    {
        return (object) $values;
    }

    function defaultResults()
    {
        return array(
            'lock_acquire' => array(row(array('lock_result' => 1))),
            'lock_release' => array(row(array('released' => 1))),
            'services' => array(
                row(array('status' => 'Active', 'account_type' => 'line', 'total' => 2)),
                row(array('status' => 'Suspended', 'account_type' => 'line', 'total' => 1)),
            ),
            'expiring' => array(row(array('overdue' => 1, 'today' => 0, 'next7' => 2, 'next30' => 4))),
            'new' => array(row(array('month' => '2026-01', 'total' => 3))),
            'ended' => array(),
            'products_top' => array(
                row(array(
                    'product_id' => 10,
                    'product_name' => 'IPTV Basic',
                    'account_type' => 'line',
                    'active_count' => 2,
                    'suspended_count' => 1,
                )),
            ),
            'products_other' => array(),
            'invoice_closed' => array(
                row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '230.00', 'total_renewals' => '1')),
                row(array('month' => '2025-11', 'product_id' => 10, 'currency' => 'EUR', 'total_amount' => '120.00', 'total_renewals' => '0')),
            ),
            'invoice_recent' => array(
                row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '120.00', 'total_thirty' => '120.00', 'total_month' => '120.00', 'total_renewals' => '2')),
                row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'EUR', 'total_amount' => '80.00', 'total_thirty' => '80.00', 'total_month' => '80.00', 'total_renewals' => '0')),
            ),
            'attention_missing_count' => array(row(array('total' => 1))),
            'attention_missing' => array(
                row(array(
                    'service_id' => 101,
                    'user_id' => 7,
                    'product_name' => 'IPTV Basic',
                    'username' => 'line_demo',
                    'date_value' => '2026-01-05',
                )),
            ),
            'attention_expired_count' => array(row(array('total' => 0))),
            'attention_expired' => array(),
        );
    }

    function resultsWith(array $overrides)
    {
        $results = defaultResults();
        foreach ($overrides as $key => $value) {
            $results[$key] = $value;
        }

        return $results;
    }

    function fresh($results = null)
    {
        \WHMCS\Database\Capsule::reset();
        \WHMCS\Database\Capsule::$results = $results === null ? defaultResults() : $results;
        \WhmcsXtreamAI\Settings::$values = array();
        \WhmcsXtreamAI\Settings::$sets = array();
        \WhmcsXtreamAI\PanelApi::$calls = array();
        $GLOBALS['xt_token_valid'] = true;
        \WhmcsXtreamAI\PanelStore::$panels = array(
            (object) array(
                'id' => 1,
                'name' => 'Main panel',
                'active' => 1,
                'last_ok' => 1,
                'last_checked' => '2026-01-01 10:00:00',
                'last_message' => 'ok',
                'key_type' => 'admin',
                'verify_ssl' => 1,
                'api_url' => 'https://panel.example.com',
                'm3u_url' => '',
                'epg_url' => '',
                'password' => 'token',
            ),
        );
    }

    function escapeForTest($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function renderReportContent(array $report, $canViewIncome = null)
    {
        return xtreamai_statistics_content(
            $report,
            'addonmodules.php?module=xtreamai',
            '<input type="hidden" name="token" value="test-token">',
            'escapeForTest',
            $canViewIncome
        );
    }

    function renderStatisticsContent($today = '2026-01-15')
    {
        $report = \WhmcsXtreamAI\Stats::report($today, true);

        return renderReportContent($report);
    }

    function renderStatisticsViewRaw()
    {
        return xtreamai_statistics_view(
            'addonmodules.php?module=xtreamai',
            '<input type="hidden" name="token" value="test-token">',
            'escapeForTest'
        );
    }

    function renderDashboard()
    {
        ob_start();
        xtreamai_render('addonmodules.php?module=xtreamai', 'dashboard', null, 0, 0);

        return (string) ob_get_clean();
    }

    function apiNames()
    {
        $names = array();
        foreach (\WhmcsXtreamAI\PanelApi::$calls as $call) {
            $names[] = $call['name'];
        }

        return $names;
    }

    function queryFor($blockName)
    {
        foreach (\WHMCS\Database\Capsule::$queries as $query) {
            if (\WHMCS\Database\Capsule::classify($query['sql']) === $blockName) {
                return $query;
            }
        }

        return null;
    }

    function countBlock($blockName)
    {
        $count = 0;
        foreach (\WHMCS\Database\Capsule::$queries as $query) {
            if (\WHMCS\Database\Capsule::classify($query['sql']) === $blockName) {
                $count++;
            }
        }

        return $count;
    }

    function runStatisticsChild($mode)
    {
        $output = array();
        $status = 0;
        exec(
            escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__FILE__)
            . ' ' . escapeshellarg('--child=' . $mode)
            . ' 2>&1',
            $output,
            $status
        );
        $body = trim(implode("\n", $output));

        return array(
            'status' => $status,
            'body' => $body,
            'data' => json_decode($body, true),
        );
    }

    require __DIR__ . '/../modules/addons/xtreamai/lib/Stats.php';
    require __DIR__ . '/../modules/addons/xtreamai/xtreamai.php';

    use WhmcsXtreamAI\Stats;

    if (isset($argv[1]) && strpos($argv[1], '--child=') === 0) {
        $childMode = substr($argv[1], 8);
        if (!function_exists('checkPermission')) {
            function checkPermission($permission, $value = true)
            {
                $GLOBALS['xt_permission_checks'][] = array($permission, $value);
                $mode = $GLOBALS['xt_permission_mode'];
                if ($mode === 'exception') {
                    throw new \RuntimeException('not allowed');
                }

                return $mode === 'true';
            }
        }
        fresh();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST = array(
            'action' => 'ajax_statistics',
            'token' => 'test-token',
            'modulelink' => 'addonmodules.php?module=xtreamai',
        );
        $GLOBALS['xt_permission_mode'] = 'true';
        if ($childMode === 'ajax_token') {
            $GLOBALS['xt_token_valid'] = false;
        }
        if ($childMode === 'ajax_no_income') {
            $GLOBALS['xt_permission_mode'] = 'false';
        }
        if ($childMode === 'ajax_exception') {
            $GLOBALS['xt_permission_mode'] = 'exception';
        }
        if ($childMode === 'ajax_busy') {
            \WHMCS\Database\Capsule::$results['lock_acquire'] = array(row(array('lock_result' => 0)));
        }
        if ($childMode === 'ajax_force') {
            $_REQUEST['force'] = '1';
        }
        if ($childMode === 'ajax_escape') {
            \WHMCS\Database\Capsule::$results['products_top'] = array(
                row(array(
                    'product_id' => 10,
                    'product_name' => '<script>alert(1)</script>',
                    'account_type' => 'line',
                    'active_count' => 1,
                    'suspended_count' => 0,
                )),
            );
        }
        if ($childMode === 'ajax_ok') {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                @session_start();
            }
            $GLOBALS['xt_require_session_closed'] = true;
        }
        xtreamai_ajax_statistics('addonmodules.php?module=xtreamai');
        exit(2);
    }

    echo "WHMCS Xtream AI Statistics tests (no WHMCS, no database)\n";

    section('A. SQL exposure, query hint, calendar and invoice ranges');

    $queries = Stats::queries('2024-02-29');
    $required = array(
        'services', 'expiring', 'new', 'ended', 'products_top', 'products_other',
        'invoice_closed', 'invoice_recent', 'attention_missing_count', 'attention_missing',
        'attention_expired_count', 'attention_expired',
    );
    $missingKeys = array();
    foreach ($required as $key) {
        if (!isset($queries[$key]) || !isset($queries[$key]['sql']) || trim((string) $queries[$key]['sql']) === '') {
            $missingKeys[] = $key;
        }
    }
    same('all SQL blocks are exposed', array(), $missingKeys);

    $allSql = '';
    $missingHint = array();
    foreach ($queries as $key => $query) {
        $allSql .= ' ' . $query['sql'];
        if (strpos($query['sql'], '/*+ MAX_EXECUTION_TIME(20000) */') === false) {
            $missingHint[] = $key;
        }
    }
    same('every query carries the execution time hint', array(), $missingHint);
    ok('no SQL uses CURDATE', stripos($allSql, 'CURDATE') === false);
    ok('no SQL uses NOW()', stripos($allSql, 'NOW()') === false);
    ok('no SQL compares to the zero date literal', strpos($allSql, '0000-00-00') === false);
    ok('the products query limits in SQL', strpos($queries['products_top']['sql'], 'LIMIT 15') !== false);
    ok('the attention queries limit in SQL', strpos($queries['attention_missing']['sql'], 'LIMIT 25') !== false && strpos($queries['attention_expired']['sql'], 'LIMIT 25') !== false);
    ok('the expiring query excludes free and one time cycles', stripos($queries['expiring']['sql'], 'freeaccount') !== false && stripos($queries['expiring']['sql'], 'onetime') !== false);
    ok('the expiring query filters the valid next due date', strpos($queries['expiring']['sql'], '1970-01-02') !== false);
    same(
        'the expiring query binds today, today+7 and today+30',
        array('2024-02-29', '2024-02-29', '2024-02-29', '2024-03-07', '2024-02-29', '2024-03-30'),
        $queries['expiring']['bindings']
    );

    $invoiceQueries = 0;
    foreach ($queries as $query) {
        if (strpos($query['sql'], 'tblinvoiceitems') !== false) {
            $invoiceQueries++;
        }
    }
    same('renewals and income use one query per range', 2, $invoiceQueries);
    ok('the recent invoice query sums thirty days and the current month', strpos($queries['invoice_recent']['sql'], 'total_thirty') !== false && strpos($queries['invoice_recent']['sql'], 'total_month') !== false);
    ok('the invoice queries sum renewals with a CASE', strpos($queries['invoice_recent']['sql'], 'total_renewals') !== false && strpos($queries['invoice_closed']['sql'], 'total_renewals') !== false);

    same(
        'twelve consecutive months ending in January across the year change',
        array('2024-02', '2024-03', '2024-04', '2024-05', '2024-06', '2024-07', '2024-08', '2024-09', '2024-10', '2024-11', '2024-12', '2025-01'),
        Stats::months('2025-01-15')
    );
    same(
        'twelve months after 31 March do not skip a month',
        array('2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'),
        Stats::months('2026-03-31')
    );
    same(
        'twelve months after 29 February keep the leap day month',
        array('2023-03', '2023-04', '2023-05', '2023-06', '2023-07', '2023-08', '2023-09', '2023-10', '2023-11', '2023-12', '2024-01', '2024-02'),
        Stats::months('2024-02-29')
    );

    section('B. Range boundaries on day 31, day 1 and leap day');

    $rangeCases = array(
        '2024-02-29' => array(
            'closed' => array('2023-03-01 00:00:00', '2024-02-01 00:00:00'),
            'recent' => array('2024-01-31 00:00:00', '2024-03-01 00:00:00', '2024-02-01 00:00:00', '2024-03-01 00:00:00', '2024-01-31 00:00:00', '2024-03-01 00:00:00'),
        ),
        '2026-03-31' => array(
            'closed' => array('2025-04-01 00:00:00', '2026-03-01 00:00:00'),
            'recent' => array('2026-03-02 00:00:00', '2026-04-01 00:00:00', '2026-03-01 00:00:00', '2026-04-01 00:00:00', '2026-03-01 00:00:00', '2026-04-01 00:00:00'),
        ),
        '2026-03-01' => array(
            'closed' => array('2025-04-01 00:00:00', '2026-03-01 00:00:00'),
            'recent' => array('2026-01-31 00:00:00', '2026-03-02 00:00:00', '2026-03-01 00:00:00', '2026-04-01 00:00:00', '2026-01-31 00:00:00', '2026-03-02 00:00:00'),
        ),
        '2026-01-01' => array(
            'closed' => array('2025-02-01 00:00:00', '2026-01-01 00:00:00'),
            'recent' => array('2025-12-03 00:00:00', '2026-01-02 00:00:00', '2026-01-01 00:00:00', '2026-02-01 00:00:00', '2025-12-03 00:00:00', '2026-01-02 00:00:00'),
        ),
        '2026-01-31' => array(
            'closed' => array('2025-02-01 00:00:00', '2026-01-01 00:00:00'),
            'recent' => array('2026-01-02 00:00:00', '2026-02-01 00:00:00', '2026-01-01 00:00:00', '2026-02-01 00:00:00', '2026-01-01 00:00:00', '2026-02-01 00:00:00'),
        ),
    );
    foreach ($rangeCases as $day => $expected) {
        $q = Stats::queries($day);
        same('closed range on ' . $day, $expected['closed'], $q['invoice_closed']['bindings']);
        same('recent range on ' . $day, $expected['recent'], $q['invoice_recent']['bindings']);
    }

    section('C. Status, income, renewals and no double counting');

    fresh();
    $report = Stats::report('2026-01-15', true);
    same('active lines are counted', 2, $report['services']['active']['lines']);
    same('suspended are counted', 1, $report['services']['status']['Suspended']);
    same('expiring buckets keep their values', array('overdue' => 1, 'today' => 0, 'next7' => 2, 'next30' => 4), $report['expiring']);
    same('income keeps currencies separate per product', array(30 => 120.0, 12 => 350.0), array('30' => $report['income']['by_product'][10]['USD']['thirty'], '12' => $report['income']['by_product'][10]['USD']['twelve']));
    same('the EUR income is not added to USD', array(30 => 80.0, 12 => 200.0), array('30' => $report['income']['by_product'][10]['EUR']['thirty'], '12' => $report['income']['by_product'][10]['EUR']['twelve']));
    same('currency totals are summed per currency', array('thirty' => 120.0, 'twelve' => 350.0), $report['income']['currencies']['USD']);
    $months = $report['monthly']['months'];
    $decIndex = array_search('2025-12', $months, true);
    $janIndex = array_search('2026-01', $months, true);
    same('closed renewals feed their month', 1, $report['monthly']['renewals'][$decIndex]);
    same('recent renewals feed the current month', 2, $report['monthly']['renewals'][$janIndex]);
    same('renewals total is closed plus current month', 3, array_sum($report['monthly']['renewals']));
    same('a successful report is not marked partial', false, $report['partial']);
    same('closed cache is written with the current month', '2026-01', json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_closed_v1'], true)['month']);

    fresh();
    $calculated = Stats::calculate('2026-01-15');
    same('calculate still returns the full report', 350.0, $calculated['income']['by_product'][10]['USD']['twelve']);

    fresh(resultsWith(array(
        'invoice_closed' => array(
            row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '100.00', 'total_renewals' => '1')),
        ),
        'invoice_recent' => array(
            row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '40.00', 'total_thirty' => '40.00', 'total_month' => '0.00', 'total_renewals' => '1')),
            row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '20.00', 'total_thirty' => '20.00', 'total_month' => '60.00', 'total_renewals' => '2')),
        ),
    )));
    $report = Stats::report('2026-01-15', true);
    same('thirty days include the closed month slice once', 60.0, $report['income']['currencies']['USD']['thirty']);
    same('twelve months are closed plus current month only', 160.0, $report['income']['currencies']['USD']['twelve']);
    $months = $report['monthly']['months'];
    same('closed month renewals are not double counted', 1, $report['monthly']['renewals'][array_search('2025-12', $months, true)]);
    same('current month renewals come from recent', 2, $report['monthly']['renewals'][array_search('2026-01', $months, true)]);

    fresh(resultsWith(array(
        'invoice_closed' => array(
            row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '100.00', 'total_renewals' => '1')),
        ),
        'invoice_recent' => array(
            row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '40.00', 'total_thirty' => '40.00', 'total_month' => '0.00', 'total_renewals' => '1')),
            row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '10.00', 'total_thirty' => '20.00', 'total_month' => '10.00', 'total_renewals' => '1')),
        ),
    )));
    $report = Stats::report('2026-01-05', true);
    same('thirty days crossing the year are summed separately', 60.0, $report['income']['currencies']['USD']['thirty']);
    same('twelve months crossing the year are closed plus current', 110.0, $report['income']['currencies']['USD']['twelve']);

    section('D. Block failures, partial cache and TTL');

    fresh(resultsWith(array(
        'ended' => array(row(array('month' => '2026-01', 'total' => 1))),
    )));
    \WHMCS\Database\Capsule::$fail['invoice_recent'] = true;
    $report = Stats::report('2026-01-15', true);
    ok('the failed recent block is reported', in_array('income', $report['errors'], true) && in_array('renewals', $report['errors'], true));
    same('the failed income is null', null, $report['income']);
    same('the failed renewals series is null', null, $report['monthly']['renewals']);
    ok('the other blocks still have values', $report['services'] !== null && $report['expiring'] !== null && $report['monthly']['new'] !== null);
    same('the failed report is marked partial', true, $report['partial']);
    $partialJson = json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_cache_v1'], true);
    same('the partial cache is marked partial', true, $partialJson['partial']);
    ok('the closed cache is still written when only recent fails', isset(\WhmcsXtreamAI\Settings::$values['stats_closed_v1']));
    $html = renderReportContent($report);
    ok('the failed chart says it is unavailable', strpos($html, 'Not available right now') !== false);
    ok('the failed chart is not shown as zero', strpos($html, 'No activity in the last 12 months') === false);

    fresh();
    \WHMCS\Database\Capsule::$fail['invoice_closed'] = true;
    $report = Stats::report('2026-01-15', true);
    ok('a failed closed block is reported', in_array('income', $report['errors'], true) && in_array('renewals', $report['errors'], true));
    ok('closed is not cached when it fails', !isset(\WhmcsXtreamAI\Settings::$values['stats_closed_v1']));

    fresh();
    \WHMCS\Database\Capsule::$fail['invoice_recent'] = true;
    Stats::report('2026-01-15', true);
    $cache = json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_cache_v1'], true);
    $cache['at'] = time() - 119;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cache);
    \WHMCS\Database\Capsule::$queries = array();
    Stats::report('2026-01-15');
    same('a partial cache at 119 seconds is reused', 0, count(\WHMCS\Database\Capsule::$queries));

    $cache['at'] = time() - 121;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cache);
    \WHMCS\Database\Capsule::$queries = array();
    Stats::report('2026-01-15');
    ok('a partial cache at 121 seconds is recalculated', count(\WHMCS\Database\Capsule::$queries) > 0);

    section('E. Closed cache reuse, month change and 24 hours');

    fresh();
    Stats::report('2026-01-15', true);
    same('the first run executes closed once', 1, countBlock('invoice_closed'));
    same('the first run executes recent once', 1, countBlock('invoice_recent'));
    \WHMCS\Database\Capsule::$queries = array();
    $again = Stats::report('2026-01-15', true);
    same('refresh reuses a valid closed cache', 0, countBlock('invoice_closed'));
    same('refresh still runs recent', 1, countBlock('invoice_recent'));
    same('refresh returns the same income', 350.0, $again['income']['by_product'][10]['USD']['twelve']);
    \WHMCS\Database\Capsule::$queries = array();
    Stats::report('2026-02-01', true);
    same('a month change recalculates closed', 1, countBlock('invoice_closed'));
    same('the closed cache takes the new month', '2026-02', json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_closed_v1'], true)['month']);

    $closed = json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_closed_v1'], true);
    $closed['at'] = time() - 86401;
    \WhmcsXtreamAI\Settings::$values['stats_closed_v1'] = json_encode($closed);
    unset(\WhmcsXtreamAI\Settings::$values['stats_cache_v1']);
    \WHMCS\Database\Capsule::$queries = array();
    Stats::report('2026-02-01', true);
    same('a closed cache older than 24 hours is recalculated', 1, countBlock('invoice_closed'));

    section('F. Cache validity, size and corruption');

    fresh();
    $cached = array(
        'v' => 1,
        'at' => time(),
        'day' => '2026-01-15',
        'partial' => false,
        'empty' => false,
        'services' => array('total' => 123, 'status' => array('Active' => 1), 'active' => array('lines' => 1, 'sub_resellers' => 0, 'top_ups' => 0)),
        'expiring' => null,
        'monthly' => array('months' => Stats::months('2026-01-15'), 'new' => null, 'renewals' => null, 'ended' => null, 'ended_supported' => true),
        'products' => null,
        'income' => null,
        'attention' => array('missing' => null, 'expired' => null),
        'errors' => array(),
    );
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cached);
    $report = Stats::report('2026-01-15');
    same('a current cache is used without queries', 0, count(\WHMCS\Database\Capsule::$queries));
    same('the cached report is returned', 123, $report['services']['total']);

    fresh();
    $cached['at'] = time() - 601;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cached);
    Stats::report('2026-01-15');
    ok('an old cache is recalculated', count(\WHMCS\Database\Capsule::$queries) > 0);

    fresh();
    $cached['at'] = time();
    $cached['day'] = '2026-01-14';
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cached);
    Stats::report('2026-01-15');
    ok('a cache from another day is recalculated', count(\WHMCS\Database\Capsule::$queries) > 0);

    fresh();
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = '{broken json';
    Stats::report('2026-01-15');
    ok('a corrupt cache is recalculated', count(\WHMCS\Database\Capsule::$queries) > 0);

    fresh();
    $wrong = $cached;
    $wrong['day'] = '2026-01-15';
    $wrong['v'] = 2;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($wrong);
    Stats::report('2026-01-15');
    ok('a cache from another version is recalculated', count(\WHMCS\Database\Capsule::$queries) > 0);

    fresh();
    $bigProducts = array();
    for ($i = 0; $i < 15; $i++) {
        $bigProducts[] = row(array(
            'product_id' => 100 + $i,
            'product_name' => str_repeat('P', 5000),
            'account_type' => 'line',
            'active_count' => 1,
            'suspended_count' => 0,
        ));
    }
    \WHMCS\Database\Capsule::$results['products_top'] = $bigProducts;
    $report = Stats::report('2026-01-15', true);
    $statsCacheWrites = 0;
    foreach (\WhmcsXtreamAI\Settings::$sets as $set) {
        if ($set[0] === 'stats_cache_v1') {
            $statsCacheWrites++;
        }
    }
    ok('a report larger than 60000 bytes is not stored', strlen((string) json_encode($report)) > 60000 && $statsCacheWrites === 0);

    section('G. Lock: one calculation at a time');

    fresh();
    Stats::report('2026-01-15', true);
    $lockQuery = queryFor('lock_acquire');
    $releaseQuery = queryFor('lock_release');
    ok('GET_LOCK is called before calculating', $lockQuery !== null && count(\WHMCS\Database\Capsule::$queries) >= 1 && \WHMCS\Database\Capsule::classify(\WHMCS\Database\Capsule::$queries[0]['sql']) === 'lock_acquire');
    ok('the lock uses the short database hash name', $lockQuery !== null && strpos((string) $lockQuery['bindings'][0], 'xtreamai_stats_') === 0 && strlen((string) $lockQuery['bindings'][0]) <= 64);
    ok('the lock query carries the hint', $lockQuery !== null && strpos($lockQuery['sql'], 'MAX_EXECUTION_TIME(20000)') !== false);
    ok('RELEASE_LOCK uses the same connection name', $releaseQuery !== null && $releaseQuery['bindings'] === $lockQuery['bindings']);
    ok('GET_LOCK waits zero seconds', $lockQuery !== null && strpos($lockQuery['sql'], 'GET_LOCK(?, 0)') !== false);

    fresh();
    Stats::report('2026-01-15', true);
    $staleCache = json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_cache_v1'], true);
    $staleCache['services']['total'] = 777;
    $staleCache['services']['status']['Active'] = 77;
    $staleCache['services']['active']['lines'] = 77;
    $staleCache['at'] = time() - 1000;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($staleCache);
    \WHMCS\Database\Capsule::$results['lock_acquire'] = array(row(array('lock_result' => 0)));
    \WHMCS\Database\Capsule::$queries = array();
    $busyWithCache = Stats::report('2026-01-15', true);
    same('a busy lock returns the latest cache of the day', 777, $busyWithCache['services']['total']);
    same('a busy lock with cache runs no data query', 0, countBlock('services') + countBlock('invoice_recent') + countBlock('invoice_closed'));
    same('a busy lock with cache does not release', 0, countBlock('lock_release'));

    fresh();
    \WHMCS\Database\Capsule::$results['lock_acquire'] = array(row(array('lock_result' => 0)));
    $busyWithoutCache = Stats::report('2026-01-15', true);
    same('a busy lock without cache reports busy', true, !empty($busyWithoutCache['busy']));
    same('a busy lock without cache runs no data query', 0, countBlock('services'));
    same('a busy lock without cache writes nothing', 0, count(\WhmcsXtreamAI\Settings::$sets));

    fresh();
    \WHMCS\Database\Capsule::$fail['lock_acquire'] = true;
    $afterError = Stats::report('2026-01-15', true);
    ok('a GET_LOCK error still calculates', $afterError['services'] !== null && empty($afterError['busy']));
    same('a failed GET_LOCK does not release', 0, countBlock('lock_release'));

    fresh();
    \WHMCS\Database\Capsule::$results['lock_acquire'] = array(row(array('lock_result' => null)));
    $afterNull = Stats::report('2026-01-15', true);
    ok('a NULL GET_LOCK still calculates', $afterNull['services'] !== null && empty($afterNull['busy']));

    section('H. Dashboard runs only activeCounts');

    fresh();
    $counts = Stats::activeCounts('2026-01-15');
    same('activeCounts returns the active lines', 2, $counts['lines']);
    same('activeCounts returns the active sub-resellers', 0, $counts['sub_resellers']);
    same('activeCounts runs only the services query', 1, count(\WHMCS\Database\Capsule::$queries));
    same('that query is the services query', 'services', \WHMCS\Database\Capsule::classify(\WHMCS\Database\Capsule::$queries[0]['sql']));

    fresh();
    $cacheForCounts = array(
        'v' => 1,
        'at' => time(),
        'day' => '2026-01-15',
        'partial' => false,
        'empty' => false,
        'services' => array('total' => 7, 'status' => array('Active' => 7), 'active' => array('lines' => 5, 'sub_resellers' => 2, 'top_ups' => 0)),
        'expiring' => null,
        'monthly' => array('months' => Stats::months('2026-01-15'), 'new' => null, 'renewals' => null, 'ended' => null, 'ended_supported' => true),
        'products' => null,
        'income' => null,
        'attention' => array('missing' => null, 'expired' => null),
        'errors' => array(),
    );
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($cacheForCounts);
    $counts = Stats::activeCounts('2026-01-15');
    same('activeCounts reads a current cache', 5, $counts['lines']);
    same('activeCounts reads a current cache without queries', 0, count(\WHMCS\Database\Capsule::$queries));

    fresh();
    \WHMCS\Database\Capsule::$fail['services'] = true;
    same('activeCounts returns null when services fails', null, Stats::activeCounts('2026-01-15'));

    fresh();
    $html = renderDashboard();
    same('the dashboard runs at most one Stats query', 1, count(\WHMCS\Database\Capsule::$queries));
    same('the dashboard queries only services', 'services', \WHMCS\Database\Capsule::classify(\WHMCS\Database\Capsule::$queries[0]['sql']));
    same('the dashboard never lists panel resellers', 0, count(array_filter(apiNames(), function ($name) {
        return $name === 'resellersPage';
    })));
    same('the dashboard never lists panel lines', 0, count(array_filter(apiNames(), function ($name) {
        return $name === 'linesPage';
    })));
    ok('the dashboard shows Active lines', strpos($html, 'Active lines') !== false);
    ok('the dashboard shows Active sub-resellers', strpos($html, 'Active sub-resellers') !== false);
    ok('the dashboard explains where the counts come from', strpos($html, 'Sold through WHMCS') !== false);
    ok('the dashboard links to Statistics', strpos($html, 'view=statistics') !== false);

    fresh();
    \WHMCS\Database\Capsule::$fail['services'] = true;
    $html = renderDashboard();
    ok('a Stats failure shows a dash instead of a false zero', preg_match('/Active lines<\/p><div class="xtai-stat__value">-<\/div>/', $html) === 1);
    ok('a Stats failure shows a dash for sub-resellers too', preg_match('/Active sub-resellers<\/p><div class="xtai-stat__value">-<\/div>/', $html) === 1);

    section('I. Statistics view opens instantly and renders from cache');

    fresh();
    $html = renderStatisticsViewRaw();
    ok('without a current cache the view shows Calculating', strpos($html, 'Calculating&#8230;') !== false || strpos($html, 'Calculating…') !== false);
    ok('without a current cache the view starts the ajax loader', strpos($html, 'data-autoload="1"') !== false && strpos($html, 'action=ajax_statistics') !== false);
    ok('the view explains the daily closed refresh', strpos($html, 'Past months are updated once a day.') !== false);
    ok('the loader has a 60 second timeout and Try again', strpos($html, '60000') !== false && strpos($html, 'Try again') !== false);
    ok('the loader retries at most 20 times every 3 seconds', strpos($html, '3000') !== false && strpos($html, '20') !== false);

    fresh();
    Stats::report(date('Y-m-d'), true);
    \WHMCS\Database\Capsule::$queries = array();
    $html = renderStatisticsViewRaw();
    ok('a current cache renders directly', strpos($html, 'data-autoload="0"') !== false && strpos($html, 'Active services') !== false && strpos($html, 'Updated ') !== false);
    ok('a current cache does not show Calculating', strpos($html, 'Calculating') === false);
    same('a current cache renders without Stats queries', 0, count(\WHMCS\Database\Capsule::$queries));

    fresh();
    Stats::report(date('Y-m-d'), true);
    $dayCache = json_decode((string) \WhmcsXtreamAI\Settings::$values['stats_cache_v1'], true);
    $dayCache['at'] = time() - 1000;
    \WhmcsXtreamAI\Settings::$values['stats_cache_v1'] = json_encode($dayCache);
    \WHMCS\Database\Capsule::$queries = array();
    $html = renderStatisticsViewRaw();
    ok('an old cache of the same day is shown with its time', strpos($html, 'Active services') !== false && strpos($html, 'Updated ') !== false);
    ok('an old cache of the same day updates itself', strpos($html, 'data-autoload="1"') !== false);
    same('showing the old cache runs no query', 0, count(\WHMCS\Database\Capsule::$queries));

    section('J. Statistics ajax endpoint');

    $ajaxToken = runStatisticsChild('ajax_token');
    ok('ajax without a valid token is refused', is_array($ajaxToken['data']) && $ajaxToken['data']['ok'] === false && strpos((string) $ajaxToken['data']['message'], 'Invalid security token') !== false);

    $ajaxNoIncome = runStatisticsChild('ajax_no_income');
    ok('ajax without income permission succeeds without amounts', is_array($ajaxNoIncome['data']) && $ajaxNoIncome['data']['ok'] === true && strpos((string) $ajaxNoIncome['data']['html'], 'Your admin role cannot view income.') !== false);
    ok('ajax JSON without income permission has no amounts', strpos($ajaxNoIncome['body'], '120.00') === false && strpos($ajaxNoIncome['body'], '350.00') === false && strpos($ajaxNoIncome['body'], '80.00') === false && strpos($ajaxNoIncome['body'], '200.00') === false);

    $ajaxException = runStatisticsChild('ajax_exception');
    ok('ajax with a permission exception has no amounts', is_array($ajaxException['data']) && $ajaxException['data']['ok'] === true && strpos($ajaxException['body'], '120.00') === false && strpos($ajaxException['body'], '350.00') === false);

    $ajaxOk = runStatisticsChild('ajax_ok');
    ok('ajax returns ok and escaped html after closing the session', is_array($ajaxOk['data']) && $ajaxOk['data']['ok'] === true && strpos((string) $ajaxOk['data']['html'], 'Active services') !== false && strpos((string) $ajaxOk['data']['html'], 'Not available right now') === false);
    ok('ajax html contains the current data', strpos((string) $ajaxOk['data']['html'], '120.00') !== false);

    $ajaxBusy = runStatisticsChild('ajax_busy');
    ok('ajax reports busy when the lock is taken and there is no cache', is_array($ajaxBusy['data']) && $ajaxBusy['data']['ok'] === false && !empty($ajaxBusy['data']['busy']));

    $ajaxEscape = runStatisticsChild('ajax_escape');
    ok('ajax html is escaped by PHP', is_array($ajaxEscape['data']) && $ajaxEscape['data']['ok'] === true && strpos((string) $ajaxEscape['data']['html'], '<script>alert(1)') === false && strpos((string) $ajaxEscape['data']['html'], '&lt;script&gt;alert(1)') !== false);

    section('K. Income permission is applied when painting');

    fresh();
    $permissionHtml = renderStatisticsContent();
    ok('without checkPermission the amount is not in the HTML', strpos($permissionHtml, '120.00') === false && strpos($permissionHtml, '350.00') === false);
    ok('without checkPermission the message is shown', strpos($permissionHtml, 'Your admin role cannot view income.') !== false);

    if (!function_exists('checkPermission')) {
        function checkPermission($permission, $value = true)
        {
            $GLOBALS['xt_permission_checks'][] = array($permission, $value);
            $mode = $GLOBALS['xt_permission_mode'];
            if ($mode === 'exception') {
                throw new \RuntimeException('not allowed');
            }

            return $mode === 'true';
        }
    }

    $GLOBALS['xt_permission_mode'] = 'exception';
    $permissionHtml = renderStatisticsContent();
    ok('with an exception the amount is not in the HTML', strpos($permissionHtml, '120.00') === false && strpos($permissionHtml, '350.00') === false);
    ok('with an exception the message is shown', strpos($permissionHtml, 'Your admin role cannot view income.') !== false);
    ok('the permission is checked by its WHMCS name', in_array(array('View Income Totals', true), $GLOBALS['xt_permission_checks'], true));

    $GLOBALS['xt_permission_mode'] = 'false';
    $permissionHtml = renderStatisticsContent();
    ok('with false permission the amount is not in the HTML', strpos($permissionHtml, '120.00') === false && strpos($permissionHtml, '350.00') === false);
    ok('with false permission the message is shown', strpos($permissionHtml, 'Your admin role cannot view income.') !== false);

    $GLOBALS['xt_permission_mode'] = 'true';
    fresh();
    \WHMCS\Database\Capsule::$results['invoice_closed'] = array(
        row(array('month' => '2025-12', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '230.00', 'total_renewals' => '1')),
    );
    \WHMCS\Database\Capsule::$results['invoice_recent'] = array(
        row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'USD', 'total_amount' => '120.00', 'total_thirty' => '120.00', 'total_month' => '120.00', 'total_renewals' => '2')),
        row(array('month' => '2026-01', 'product_id' => 10, 'currency' => 'EUR', 'total_amount' => '80.00', 'total_thirty' => '80.00', 'total_month' => '80.00', 'total_renewals' => '0')),
    );
    $permissionHtml = renderStatisticsContent();
    ok('with permission the amounts are shown', strpos($permissionHtml, '120.00 USD') !== false && strpos($permissionHtml, '350.00 USD') !== false);
    ok('with permission the message is not shown', strpos($permissionHtml, 'Your admin role cannot view income.') === false);
    ok('the two currencies are listed apart with a separator', strpos($permissionHtml, '120.00 USD') !== false && strpos($permissionHtml, '80.00 EUR') !== false && strpos($permissionHtml, ' &middot; ') !== false);
    ok('the income footnote is shown', strpos($permissionHtml, 'Paid invoices, after promotions, before tax. Partial refunds are not subtracted.') !== false);

    section('L. Escaping, empty, termination column and screen structure');

    fresh();
    \WHMCS\Database\Capsule::$results['products_top'] = array(
        row(array(
            'product_id' => 10,
            'product_name' => '<script>alert(1)</script>',
            'account_type' => 'line',
            'active_count' => 1,
            'suspended_count' => 0,
        )),
    );
    \WHMCS\Database\Capsule::$results['attention_missing'] = array(
        row(array(
            'service_id' => 101,
            'user_id' => 7,
            'product_name' => '<script>alert(2)</script>',
            'username' => '<img src=x onerror=alert(3)>',
            'date_value' => '2026-01-05',
        )),
    );
    $html = renderStatisticsContent();
    ok('the product script tag is escaped', strpos($html, '<script>alert(1)') === false && strpos($html, '&lt;script&gt;alert(1)') !== false);
    ok('the username is escaped', strpos($html, '<img src=x') === false && strpos($html, '&lt;img src=x') !== false);

    fresh();
    \WHMCS\Database\Capsule::$hasTerminationDate = false;
    $report = Stats::report('2026-01-15', true);
    same('a missing termination column leaves the series null', null, $report['monthly']['ended']);
    same('the missing termination column is flagged', false, $report['monthly']['ended_supported']);
    $html = renderReportContent($report);
    ok('the view explains the missing termination date', strpos($html, 'does not store termination dates') !== false);

    fresh();
    \WHMCS\Database\Capsule::$results = array();
    $report = Stats::report('2026-01-15', true);
    same('no services makes the report empty', true, $report['empty']);
    $html = renderReportContent($report);
    ok('an empty installation shows a simple message', strpos($html, 'No Xtream AI services yet') !== false);
    ok('an empty installation shows no zero cards', strpos($html, 'Active services') === false);

    fresh();
    \WHMCS\Database\Capsule::$results['new'] = array(
        row(array('month' => '2025-04', 'total' => 1)),
        row(array('month' => '2026-01', 'total' => 4)),
    );
    \WHMCS\Database\Capsule::$results['ended'] = array(row(array('month' => '2025-08', 'total' => 1)));
    \WHMCS\Database\Capsule::$results['attention_expired_count'] = array(row(array('total' => 1)));
    \WHMCS\Database\Capsule::$results['attention_expired'] = array(
        row(array(
            'service_id' => 205,
            'user_id' => 9,
            'product_name' => 'IPTV Pro',
            'username' => 'old_line',
            'date_value' => '2025-12-01',
        )),
    );
    $report = Stats::report('2026-01-15', true);
    $html = renderReportContent($report);
    ok('the title and updated time are shown', strpos($html, '<h2>Statistics</h2>') !== false && strpos($html, 'Updated ') !== false);
    ok('the refresh form posts refresh_statistics with the token', strpos($html, 'value="refresh_statistics"') !== false && strpos($html, 'name="token"') !== false && strpos($html, '>Refresh<') !== false && strpos($html, 'data-xtai-stats-refresh="1"') !== false);
    ok('the six summary cards are present', strpos($html, 'Active services') !== false && strpos($html, 'Suspended') !== false && strpos($html, 'Overdue') !== false && strpos($html, 'Due today') !== false && strpos($html, 'Due in 7 days') !== false && strpos($html, 'Due in 30 days') !== false);
    ok('the thirty day card says it includes seven days', strpos($html, 'Includes the next 7 days') !== false);
    ok('the three charts are present', strpos($html, 'New services') !== false && strpos($html, 'Renewals') !== false && strpos($html, 'Ended services') !== false);
    ok('the current month is marked as so far', strpos($html, 'so far') !== false);
    ok('the view as table details are present', strpos($html, '<details') !== false && strpos($html, 'View as table') !== false);
    ok('charts expose hover and keyboard focus', strpos($html, 'tabindex="0"') !== false && strpos($html, 'aria-label=') !== false);
    ok('the tight linked service URL is used', strpos($html, 'clientsservices.php?userid=9&amp;id=205') !== false);
    ok('the last known panel date is labelled', strpos($html, 'Last known date') !== false);
    ok('the daily closed refresh note is shown', strpos($html, 'Past months are updated once a day.') !== false);

    fresh();
    \WHMCS\Database\Capsule::$results['new'] = array();
    \WHMCS\Database\Capsule::$results['invoice_closed'] = array();
    \WHMCS\Database\Capsule::$results['invoice_recent'] = array();
    \WHMCS\Database\Capsule::$results['ended'] = array();
    $report = Stats::report('2026-01-15', true);
    $html = renderReportContent($report);
    ok('all zero charts say there is no activity', substr_count($html, 'No activity in the last 12 months') === 3);

    echo "\nSUMMARY: passed=" . $GLOBALS['passed'] . " failed=" . $GLOBALS['failed'] . "\n";
    exit($GLOBALS['failed'] === 0 ? 0 : 1);
}
