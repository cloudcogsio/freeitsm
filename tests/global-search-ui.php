<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search in the browser: the results endpoint and page, the home-page
 * box and the Ctrl-K row - all absent until an administrator switches Global
 * Search on.
 *
 * Over real HTTP with a session written for the call (run as www-data so the
 * web server can read it). Needs FREEITSM_TEST_URL, e.g. http://localhost
 * inside the app container.
 *
 *   php tests/global-search-ui.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/global.php';
require_once __DIR__ . '/../includes/search/keywords.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
if ($base === '') { echo "SKIPPED: set FREEITSM_TEST_URL to this install's address.\n"; exit(0); }

$W = 'zzgsui';
$f = [];
$snap = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'")->fetchColumn();
$sessions = [];
try {
    $f = gsFixtures($conn, $W);
    $analyst = $f['analyst']['full'];

    /** GET a page as this analyst; returns [status, body, Location]. */
    $get = function (string $path, int $analystId) use ($base, &$sessions): array {
        $sid = 'zzgs' . bin2hex(random_bytes(8));
        $dir = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\');
        file_put_contents("$dir/sess_$sid", 'analyst_id|i:' . $analystId . ';analyst_name|s:4:"ZZgs";csrf_token|s:4:"zzgs";');
        $sessions[] = "$dir/sess_$sid";
        $ch = curl_init("$base/$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => ["Cookie: PHPSESSID=$sid"]]);
        $raw = (string)curl_exec($ch);
        $hs  = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        preg_match('~^Location:\s*(\S+)~mi', $head, $loc);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $hs), $loc[1] ?? null];
    };
    $off = fn() => $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    $on  = fn() => globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, '1');

    echo "Switched off\n";
    $off();
    [$code, , $loc] = $get('search/?q=' . $W, $analyst);
    check('off_page_redirects', [$code, $loc !== null && !str_contains($loc, 'search')], [302, true]);
    [$code] = $get('api/search/query.php?q=' . $W, $analyst);
    check('off_endpoint_404', $code, 404);

    echo "Switched on\n";
    $on();
    [$code, $body] = $get('api/search/query.php?q=' . $W, $analyst);
    $d = json_decode($body, true) ?: [];
    check('on_endpoint_returns_groups', [$code, !empty($d['success']), ($d['groups'][0]['results'][0]['link'] ?? '') !== ''], [200, true, true]);
    check('...and says whether the index is current', array_key_exists('index_current', $d), true);
    [$code, $body] = $get('api/search/query.php?q=' . str_repeat('zz ', 4000), $analyst);
    check('endpoint_never_leaks_exception_text', str_contains($body, 'SQLSTATE') || str_contains($body, 'PDO'), false);
    [$code, $body] = $get('search/?q=' . $W, $analyst);
    check('the page loads', [$code, str_contains($body, 'id="gs-input"')], [200, true]);
    check('...with the query in the box, escaped', str_contains($body, 'value="' . $W . '"'), true);
    [, $body] = $get('search/?q=' . urlencode('"><script>x</script>'), $analyst);
    check('...a hostile query is escaped', str_contains($body, '"><script>x</script>'), false);
    [$code, $body] = $get('api/search/query.php?q=' . $W, 0);
    check('no session, no results', str_contains($body, '"groups"'), false);

    echo "Picker data\n";
    $pd = globalSearchPickerData($conn, $analyst);
    check('groups in display order', array_column($pd['groups'], 'key'), array_values(array_intersect(SEARCH_KEYWORD_GROUPS, array_column($pd['groups'], 'key'))));
    if (isMultiTenant($conn)) {
        check('multi-company: companies listed', [$pd['multi_company'], in_array($f['tenant_name']['A'], array_column($pd['companies'], 'name'), true)], [true, true]);
        $pa = globalSearchPickerData($conn, $f['analyst']['onlyA']);
        check('...only those the analyst can access', in_array($f['tenant_name']['B'], array_column($pa['companies'], 'name'), true), false);
    } else {
        check('picker_data_single_company', [$pd['companies'], $pd['multi_company']], [[], false]);
    }

    echo "Home page\n";
    $off();
    [, $body] = $get('index.php', $analyst);
    check('landing_box_absent_when_off', str_contains($body, 'id="gs-landing"'), false);
    check('...and no picker data on the page', str_contains($body, 'window.GS_DATA'), false);
    $on();
    [, $body] = $get('index.php', $analyst);
    check('landing_box_present_when_on', str_contains($body, 'id="gs-landing"'), true);
    check('...with the pickers loaded', str_contains($body, 'search-box.js?v='), true);
    if (!isMultiTenant($conn)) {
        check('landing_has_no_company_data_single_company', str_contains($body, '"multi_company":false'), true);
    } else {
        echo "  skip landing_has_no_company_data_single_company (multi-company install)\n";
    }

    echo "Ctrl-K\n";
    $off();
    [, $body] = $get('tickets/', $analyst);
    check('palette_flag_false_when_off', str_contains($body, 'window.CP_GLOBAL_SEARCH = false'), true);
    $on();
    [, $body] = $get('tickets/', $analyst);
    check('palette_flag_true_when_on', str_contains($body, 'window.CP_GLOBAL_SEARCH = true'), true);
    [, $body] = $get('index.php', $analyst);
    check('landing_loads_palette', str_contains($body, 'command-palette.js?v='), true);
} finally {
    foreach ($sessions as $s) @unlink($s);
    if ($f) gsFixturesDrop($conn, $f);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = '" . GLOBAL_SEARCH_SETTING . "'");
    if ($snap !== false) globalSearchSettingPut($conn, GLOBAL_SEARCH_SETTING, (string)$snap);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
