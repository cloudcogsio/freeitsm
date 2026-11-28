<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GlobalSearchService: keywords, scope builders (analyst and API key), the
 * install switch and the result shape.
 *
 *   php tests/global-search-service.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';
require_once __DIR__ . '/../includes/search/global.php';
require_once __DIR__ . '/../includes/services/search.php';
require_once __DIR__ . '/../api/v1/lib/auth.php';   // apiEffectiveCompanyScope() for the key fixtures

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}
/** [type:id, ...] of every record in a service result, sorted. */
function ids(array $res): array {
    $out = [];
    foreach (($res['groups'] ?? []) as $g) foreach ($g['results'] as $r) $out[] = $r['type'] . ':' . $r['id'];
    foreach (($res['results'] ?? []) as $r) $out[] = $r['type'] . ':' . $r['id'];
    sort($out);
    return $out;
}

$W = 'zzgspebble';
$f = [];
$extraTasks = [];
$setting = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'global_search_enabled'")->fetchColumn();
try {
    $f = gsFixtures($conn, $W);
    $full = $f['analyst']['full']; $onlyA = $f['analyst']['onlyA'];
    $svc = fn(array $scope, string $q, array $o = []) => GlobalSearchService::search($conn, $scope, $q, $o);

    echo "Setting\n";
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'global_search_enabled'");
    check('setting_defaults_off', globalSearchEnabled($conn), false);
    $conn->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('global_search_enabled', '1')");
    check('...on when set to 1', globalSearchEnabled($conn), true);

    echo "Fail closed\n";
    // A scope with no analyst (hand-built, or a builder bug) must not see members-only projects.
    $noAnalyst = searchScopeForAnalystAllCompanies($conn, $onlyA);
    unset($noAnalyst['analyst_id']);
    $got = ids($svc($noAnalyst, "in:projects $W", ['limit' => 100]));
    check('scope_without_analyst_hides_members_only_projects', in_array('project:' . $f['project']['private'], $got, true), false);
    check('POSITIVE CONTROL: ...and still finds an ordinary project', in_array('project:' . $f['project']['A'], $got, true), true);

    echo "Explained non-answers\n";
    $sFull = searchScopeForAnalystAllCompanies($conn, $full);
    $r = $svc($sFull, 'in:tasks after:2026-01-01');
    check('keyword_only_query_explains', [$r['ok'], $r['reason']], [false, 'no_usable_terms']);
    if (searchMinTokenSize($conn) >= 3) {
        $r = $svc($sFull, 'to do');
        check('short_words_dropped_and_reported', [$r['reason'], $r['dropped']], ['no_usable_terms', ['to', 'do']]);
    } else {
        echo "  skip short_words_dropped_and_reported (innodb_ft_min_token_size < 3)\n";
    }

    echo "Companies\n";
    $sA = searchScopeForAnalystAllCompanies($conn, $onlyA);
    $hidden = $svc($sA, "company:\"{$f['tenant_name']['B']}\" $W");
    $nowhere = $svc($sA, "company:ZZgsNoSuchCo $W");
    check('company_inaccessible_equals_nonexistent', $hidden, $nowhere);
    check('...no groups, a notice', [$hidden['groups'], in_array('company_not_found', $hidden['notices'], true)], [[], true]);
    $r = $svc($sFull, "company:\"{$f['tenant_name']['A']}\" $W");
    $got = ids($r);
    check('company_narrows: A task in', in_array('task:' . $f['task']['A'], $got, true), true);
    check('...B task out', in_array('task:' . $f['task']['B'], $got, true), false);
    check('...shared article still in', in_array('kb_article:' . $f['article']['shared'], $got, true), true);
    check('...Default (NULL) task out', in_array('task:' . $f['task']['null'], $got, true), false);

    echo "Groups and paging\n";
    $r = $svc($sFull, "in:tasks $W", ['limit' => 1]);
    check('single_group_is_flat_and_paged: total', [$r['group'] ?? null, $r['total'] ?? null, count($r['results'] ?? [])], ['tasks', 3, 1]);
    $r2 = $svc($sFull, "in:tasks $W", ['limit' => 1, 'offset' => 1]);
    check('...offset gives another record', ($r2['results'][0]['id'] ?? 0) !== ($r['results'][0]['id'] ?? 0), true);
    for ($i = 0; $i < 3; $i++) {
        $conn->prepare("INSERT INTO tasks (title, description, created_by_id, tenant_id) VALUES (?,?,?,?)")
             ->execute(["ZZgs extra $i", "$W extra", $full, $f['tenant']['A']]);
        $extraTasks[] = $tid = (int)$conn->lastInsertId();
        searchIndexRecord($conn, 'task', $tid);
    }
    $r = $svc($sFull, $W);
    $tasks = array_values(array_filter($r['groups'], fn($g) => $g['group'] === 'tasks'))[0] ?? null;
    check('top_three_per_group', [$tasks['total'] ?? null, count($tasks['results'] ?? [])], [6, 3]);
    $one = $tasks['results'][0] ?? [];
    check('a record has its display fields', array_keys($one), ['type', 'id', 'title', 'reference', 'company_id', 'company_name', 'created', 'link', 'snippet', 'matched', 'internal']);
    check('...link from entityLink()', $one['link'] ?? null, 'tasks/?task=' . ($one['id'] ?? 0));
    check('...the title comes from the record, not the index', str_starts_with((string)($one['title'] ?? ''), 'ZZgs'), true);
    $two = array_column($svc($sFull, "in:tasks in:changes $W")['groups'], 'group'); sort($two);
    check('two in: groups give grouped results', $two, ['changes', 'tasks']);
    check('a group the reader may not open is dropped', $svc(searchScopeForAnalystAllCompanies($conn, $full, ['allowed_modules' => ['tasks']]), "in:changes $W")['groups'], []);
    check('unknown module notice reaches the result', in_array('unknown_module:widgets', $svc($sFull, "in:widgets $W")['notices'], true), true);

    echo "API key scope\n";
    $key = fn(array $perms, ?array $companies) => ['id' => 0, 'analyst_id' => $full, 'permissions' => $perms,
        'company_scope' => apiEffectiveCompanyScope($conn, $full, $companies)];
    $allRead = ['tickets' => ['read'], 'ticket_notes' => ['read'], 'tasks' => ['read'], 'changes' => ['read'], 'problems' => ['read'],
                'contracts' => ['read'], 'projects' => ['read'], 'knowledge' => ['read'], 'documents' => ['read']];
    $groupsOf = fn(array $res) => array_column($res['groups'], 'group');
    $r = $svc(searchScopeForApiKey($conn, $key($allRead, null)), $W);
    check('POSITIVE CONTROL: a key with changes:read gets changes', in_array('changes', $groupsOf($r), true), true);
    $noCh = $allRead; unset($noCh['changes']);
    check('api_scope_respects_key: no changes:read, no changes', in_array('changes', $groupsOf($svc(searchScopeForApiKey($conn, $key($noCh, null)), $W)), true), false);
    $r = $svc(searchScopeForApiKey($conn, $key($allRead, [$f['tenant']['A']])), "in:tasks $W", ['limit' => 100]);
    $got = ids($r);
    check('key limited to company A: A task in', in_array('task:' . $f['task']['A'], $got, true), true);
    check('...B task out', in_array('task:' . $f['task']['B'], $got, true), false);
    $noNotes = $allRead; unset($noNotes['ticket_notes']);
    check('no ticket_notes:read -> internal notes excluded', searchScopeForApiKey($conn, $key($noNotes, null))['exclude_internal_notes'], true);
    check('ticket_notes:read -> internal notes included', searchScopeForApiKey($conn, $key($allRead, null))['exclude_internal_notes'], false);
} finally {
    foreach ($extraTasks as $id) {
        $conn->prepare("DELETE FROM search_documents WHERE source_type = 'task' AND source_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]);
    }
    if ($f) gsFixturesDrop($conn, $f);
    $conn->exec("DELETE FROM system_settings WHERE setting_key = 'global_search_enabled'");
    if ($setting !== false) {
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('global_search_enabled', ?)")->execute([$setting]);
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
