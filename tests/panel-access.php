<?php

namespace WhmcsXtreamAI {
    final class FakeCurl
    {
        public static $handles = array();
        public static $requests = array();
        public static $responses = array();

        public static function reset(array $responses)
        {
            self::$handles = array();
            self::$requests = array();
            self::$responses = $responses;
        }
    }

    final class PanelStore
    {
        public static $keyType = 'admin';

        public static function find($panelId)
        {
            return (object) array(
                'id' => $panelId,
                'name' => 'Panel One',
                'api_url' => 'https://panel.example.com/',
                'password' => 'token-demo-123',
                'active' => 1,
                'verify_ssl' => 1,
                'key_type' => self::$keyType,
                'admin_owner_member_id' => 1001,
            );
        }
    }

    function curl_init($url)
    {
        $id = count(FakeCurl::$handles) + 1;
        FakeCurl::$handles[$id] = array('url' => $url, 'method' => 'GET', 'headers' => array(), 'body' => null);

        return $id;
    }

    function curl_setopt_array($handle, array $options)
    {
        if (isset($options[CURLOPT_CUSTOMREQUEST])) {
            FakeCurl::$handles[$handle]['method'] = $options[CURLOPT_CUSTOMREQUEST];
        }
        if (isset($options[CURLOPT_HTTPHEADER])) {
            FakeCurl::$handles[$handle]['headers'] = $options[CURLOPT_HTTPHEADER];
        }

        return true;
    }

    function curl_setopt($handle, $option, $value)
    {
        if ($option === CURLOPT_POSTFIELDS) {
            FakeCurl::$handles[$handle]['body'] = $value;
        }

        return true;
    }

    function curl_exec($handle)
    {
        FakeCurl::$requests[] = FakeCurl::$handles[$handle];
        $response = array_shift(FakeCurl::$responses);
        if ($response === null) {
            $response = array(500, array('error' => 'internal', 'message' => 'No fake response left.'));
        }
        $headerBlock = 'HTTP/1.1 ' . $response[0] . " Fake\r\nContent-Type: application/json\r\n\r\n";
        FakeCurl::$handles[$handle]['status'] = $response[0];
        FakeCurl::$handles[$handle]['header_size'] = strlen($headerBlock);

        return $headerBlock . json_encode($response[1]);
    }

    function curl_errno($handle)
    {
        return 0;
    }

    function curl_error($handle)
    {
        return '';
    }

    function curl_getinfo($handle, $option)
    {
        if ($option === CURLINFO_HTTP_CODE) {
            return FakeCurl::$handles[$handle]['status'];
        }
        if ($option === CURLINFO_HEADER_SIZE) {
            return FakeCurl::$handles[$handle]['header_size'];
        }

        return null;
    }

    function curl_close($handle)
    {
    }
}

namespace {
    $GLOBALS['passed'] = 0;
    $GLOBALS['failed'] = 0;

    function decrypt($value)
    {
        return (string) $value;
    }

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

    function snapshot($expires)
    {
        return array('mode' => 'credits', 'credits' => 150.0, 'max_users' => null, 'active_users' => null, 'billing_expires' => $expires);
    }

    function lastRequest()
    {
        $requests = \WhmcsXtreamAI\FakeCurl::$requests;

        return $requests ? $requests[count($requests) - 1] : null;
    }

    function requestHeader($request, $name)
    {
        foreach ((array) $request['headers'] as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strcasecmp(trim($parts[0]), $name) === 0) {
                return trim($parts[1]);
            }
        }

        return null;
    }

    function requestBody($request)
    {
        return $request['body'] === null ? null : json_decode($request['body'], true);
    }

    function failure(callable $fn)
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    require __DIR__ . '/../modules/addons/xtreamai/lib/PanelApiRequestException.php';
    require __DIR__ . '/../modules/addons/xtreamai/lib/PanelHttpClient.php';
    require __DIR__ . '/../modules/addons/xtreamai/lib/PanelApi.php';

    use WhmcsXtreamAI\FakeCurl;
    use WhmcsXtreamAI\PanelApi;
    use WhmcsXtreamAI\PanelStore;

    $expiryPath = 'https://panel.example.com/panel-api/v1/resellers/55501/billing/expiry';
    $adminKeyMessage = 'Managing reseller panel access requires an admin panel key on this panel entry.';

    echo "WHMCS Xtream AI reseller panel access API tests (no network)\n";

    section('A. Reading the access expiry');

    FakeCurl::reset(array(array(200, snapshot(1924991999))));
    same('a timestamp is returned as an integer', 1924991999, PanelApi::resellerBillingExpiry(1, '55501'));
    same('the read uses the billing snapshot', 'https://panel.example.com/panel-api/v1/resellers/55501/billing', lastRequest()['url']);
    same('the read is a GET', 'GET', lastRequest()['method']);
    same('the read sends no body', null, lastRequest()['body']);
    same('the read sends no idempotency key', null, requestHeader(lastRequest(), 'Idempotency-Key'));

    FakeCurl::reset(array(array(200, snapshot(null))));
    same('never expires is returned as null', null, PanelApi::resellerBillingExpiry(1, '55501'));

    FakeCurl::reset(array(array(200, array('mode' => 'credits', 'credits' => 1.0))));
    same(
        'a snapshot without the expiry is an error, never read as never expires',
        'The panel did not return the reseller access expiry.',
        failure(static function () {
            PanelApi::resellerBillingExpiry(1, '55501');
        })
    );

    section('B. Setting an absolute expiry');

    FakeCurl::reset(array(array(200, snapshot(1924991999))));
    same(
        'set returns the expiry from the response',
        1924991999,
        PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'WHMCS payment service #135', 'key-demo-1')
    );
    $request = lastRequest();
    same('set posts to the expiry endpoint', $expiryPath, $request['url']);
    same('set is a POST', 'POST', $request['method']);
    same(
        'set sends the timestamp and the reason',
        array('billing_expires' => 1924991999, 'reason' => 'WHMCS payment service #135'),
        requestBody($request)
    );
    same('set sends the given idempotency key', 'key-demo-1', requestHeader($request, 'Idempotency-Key'));
    same('set sends JSON', 'application/json', requestHeader($request, 'Content-Type'));
    ok('the user agent carries the new version', strpos((string) requestHeader($request, 'User-Agent'), 'whmcs-xtreamai/1.15.0') === 0);

    FakeCurl::reset(array(array(200, snapshot(null))));
    same('set never expires returns null', null, PanelApi::setResellerBillingExpiry(1, '55501', null, 'WHMCS payment service #135'));
    $request = lastRequest();
    ok('set never expires sends an explicit null', strpos((string) $request['body'], '"billing_expires":null') !== false, (string) $request['body']);
    ok(
        'set without a key still sends a generated idempotency key',
        preg_match('/^[0-9a-f]{32}$/', (string) requestHeader($request, 'Idempotency-Key')) === 1
    );

    FakeCurl::reset(array(array(200, snapshot(1700000000))));
    PanelApi::setResellerBillingExpiry(1, '55501', 1700000000, str_repeat('r', 140));
    same('the reason is cut to 100 characters', 100, strlen(requestBody(lastRequest())['reason']));

    FakeCurl::reset(array());
    same(
        'a zero timestamp is refused before the request',
        'The reseller access expiry must be a positive timestamp or never.',
        failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 0, 'x');
        })
    );
    same('the refused value sends nothing', 0, count(FakeCurl::$requests));

    section('C. Extending by days');

    $key = hash('sha256', 'whmcs-access|135|never|30');
    FakeCurl::reset(array(array(200, snapshot(1800000000))));
    same('extend returns the new expiry', 1800000000, PanelApi::extendResellerBillingExpiry(1, '55501', 30, 'WHMCS payment service #135', $key));
    $request = lastRequest();
    same('extend posts to the expiry endpoint', $expiryPath, $request['url']);
    same(
        'extend sends the days and the reason',
        array('extend_days' => 30, 'reason' => 'WHMCS payment service #135'),
        requestBody($request)
    );
    same('extend sends the derived idempotency key', $key, requestHeader($request, 'Idempotency-Key'));

    foreach (array(0, 3651, -1) as $days) {
        FakeCurl::reset(array());
        same(
            'extend refuses ' . $days . ' days before the request',
            'The days of reseller access must be between 1 and 3650.',
            failure(static function () use ($days) {
                PanelApi::extendResellerBillingExpiry(1, '55501', $days, 'x');
            })
        );
        same('extend with ' . $days . ' days sends nothing', 0, count(FakeCurl::$requests));
    }

    section('D. Admin key required');

    PanelStore::$keyType = 'reseller';
    $calls = array(
        'read' => static function () {
            PanelApi::resellerBillingExpiry(1, '55501');
        },
        'set' => static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        },
        'extend' => static function () {
            PanelApi::extendResellerBillingExpiry(1, '55501', 30, 'x');
        },
    );
    foreach ($calls as $label => $fn) {
        FakeCurl::reset(array(array(200, snapshot(1))));
        same($label . ' with a reseller key is refused', $adminKeyMessage, failure($fn));
        same($label . ' with a reseller key sends nothing', 0, count(FakeCurl::$requests));
    }
    PanelStore::$keyType = 'admin';

    section('E. Panel errors');

    $unsupported = 'This panel does not support managing reseller access yet. Update the panel, or set Panel access to Not managed on this product.';
    FakeCurl::reset(array(array(404, array('error' => 'not_found', 'message' => 'Unknown endpoint.', 'request_id' => 'req-demo-1'))));
    same(
        'an unknown endpoint says the panel does not support it yet',
        $unsupported,
        failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        })
    );

    FakeCurl::reset(array(array(404, array('error' => 'not_found', 'message' => 'Unknown endpoint.', 'request_id' => 'req-demo-2'))));
    same(
        'the same applies to extend',
        $unsupported,
        failure(static function () {
            PanelApi::extendResellerBillingExpiry(1, '55501', 30, 'x');
        })
    );

    FakeCurl::reset(array(array(404, array('error' => 'not_found', 'message' => 'Reseller not found.', 'request_id' => 'req-demo-3'))));
    same(
        'an unknown reseller keeps the usual not found message',
        'The requested resource was not found on the panel. Reseller not found.',
        failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        })
    );

    FakeCurl::reset(array(array(422, array('error' => 'not_a_reseller', 'message' => 'The target account is an administrator.', 'request_id' => 'req-demo-4'))));
    same(
        'an administrator target keeps the panel message',
        'The panel rejected the request values. The target account is an administrator.',
        failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        })
    );

    FakeCurl::reset(array(array(403, array('error' => 'insufficient_scope', 'message' => 'This API key lacks the required scope: resellers:write.', 'request_id' => 'req-demo-5'))));
    same(
        'a missing scope keeps the panel message',
        'The API token is not permitted to perform this action. This API key lacks the required scope: resellers:write.',
        failure(static function () {
            PanelApi::extendResellerBillingExpiry(1, '55501', 30, 'x');
        })
    );

    FakeCurl::reset(array(array(200, array('mode' => 'credits'))));
    same(
        'a write response without the expiry is an error',
        'The panel did not return the reseller access expiry.',
        failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        })
    );

    FakeCurl::reset(array(array(404, array('error' => 'not_found', 'message' => 'Unknown endpoint.'))));
    ok(
        'the token never appears in an error',
        strpos((string) failure(static function () {
            PanelApi::setResellerBillingExpiry(1, '55501', 1924991999, 'x');
        }), 'token-demo-123') === false
    );

    echo "\nSUMMARY: passed=" . $GLOBALS['passed'] . " failed=" . $GLOBALS['failed'] . "\n";
    exit($GLOBALS['failed'] === 0 ? 0 : 1);
}
