<?php
/* 🔴 NEVER OVER THE WEB. A test writes to the real tables. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Global Search must never return a record from a module or company the
 * analyst cannot open, and must judge it INSIDE the query.
 *
 * Every denial has a positive control: the same record, found once the
 * permission is there. A check that only proves absence passes just as happily
 * when the index is empty or the query is broken.
 *
 *   php tests/global-search-permissions.php
 */
require_once __DIR__ . '/support/global-search-fixtures.php';

$conn = connectToDatabase();
$pass = 0; $fail = 0;
function check(string $label, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok   $label\n"; return; }
    $fail++;
    echo "  FAIL $label\n         got:  " . var_export($got, true) . "\n         want: " . var_export($want, true) . "\n";
}

if (!isMultiTenant($conn)) { echo "SKIP: needs a multi-company install (the fixtures add two companies, so run once more)\n"; }

$W = 'zzgsquartz';
$f = [];
try {
    $f = gsFixtures($conn, $W);
    $full   = $f['analyst']['full'];
    $onlyA  = $f['analyst']['onlyA'];
    $member = $f['analyst']['member'];
    $finds  = fn(array $scope, string $type, int $id) => gsFinds($conn, $scope, $W, $type, $id);

    echo "Modules\n";
    $allMods = gsAllCompaniesScope($conn, $full);
    check('POSITIVE CONTROL: full finds the change', $finds($allMods, 'change', $f['change']['A']), true);
    $noChanges = gsAllCompaniesScope($conn, $full, ['allowed_modules' => ['tickets', 'tasks', 'problems', 'contracts', 'projects', 'knowledge']]);
    check('no_module_no_hits: without Changes, no change', $finds($noChanges, 'change', $f['change']['A']), false);
    check('...still finds a task', $finds($noChanges, 'task', $f['task']['A']), true);
    $res = searchCorpusQuery($conn, $W, $noChanges, ['limit' => 100]);
    $types = [];
    foreach ($res['results'] as $g) foreach ($g['hits'] as $h) $types[$h['source_type']] = true;
    check('...and the count holds no change either', isset($types['change']), false);

    echo "Companies\n";
    $scopeA = gsAllCompaniesScope($conn, $onlyA);
    check('POSITIVE CONTROL: onlyA finds the A task', $finds($scopeA, 'task', $f['task']['A']), true);
    foreach (['task', 'change', 'problem', 'contract', 'project'] as $type) {
        check("other_company_hidden: B $type", $finds($scopeA, $type, $f[$type]['B']), false);
        check("...full finds B $type", $finds($allMods, $type, $f[$type]['B']), true);
    }
    check('null_company_task_needs_default: onlyA', $finds($scopeA, 'task', $f['task']['null']), false);
    check('...full (has Default) finds it', $finds($allMods, 'task', $f['task']['null']), true);
    check('shared_article_visible_to_all: onlyA', $finds($scopeA, SEARCH_SOURCE_KB_ARTICLE, $f['article']['shared']), true);
    check('...but not the B article', $finds($scopeA, SEARCH_SOURCE_KB_ARTICLE, $f['article']['B']), false);

    echo "Record rules\n";
    check('members_only_project_hidden_from_non_member', $finds($scopeA, 'project', $f['project']['private']), false);
    check('POSITIVE CONTROL: the member finds it', $finds(gsAllCompaniesScope($conn, $member), 'project', $f['project']['private']), true);
    check('archived_article_excluded', $finds($allMods, SEARCH_SOURCE_KB_ARTICLE, $f['article']['archived']), false);
    check('draft_article_included', $finds($allMods, SEARCH_SOURCE_KB_ARTICLE, $f['article']['draft']), true);
    check('deleted_document_excluded', $finds($scopeA, SEARCH_SOURCE_DOCUMENT, $f['document']['deleted']), false);
    check('POSITIVE CONTROL: the live document is found (active company A)', $finds($scopeA, SEARCH_SOURCE_DOCUMENT, $f['document']['live']), true);

    echo "Live company (no re-index)\n";
    $conn->prepare("UPDATE changes SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['B'], $f['change']['A']]);
    check('moved_record_hidden_from_old_company_without_reindex', $finds($scopeA, 'change', $f['change']['A']), false);
    $conn->prepare("UPDATE changes SET tenant_id = ? WHERE id = ?")->execute([$f['tenant']['A'], $f['change']['A']]);
    check('POSITIVE CONTROL: moved back, found again', $finds($scopeA, 'change', $f['change']['A']), true);

    echo "Fail closed\n";
    check('empty_company_set_matches_nothing', $finds(gsAllCompaniesScope($conn, $full, ['tenant_ids' => []]), 'task', $f['task']['A']), false);
    check('empty company set: shared article too', $finds(gsAllCompaniesScope($conn, $full, ['tenant_ids' => []]), SEARCH_SOURCE_KB_ARTICLE, $f['article']['shared']), false);

    echo "Legacy scopes unchanged\n";
    // The inbox scope: tickets only, active company. Our records never appear in it.
    $inbox = searchScopeForAnalyst($conn, $full, ['include_internal' => true, 'require_ticket' => true]);
    check('legacy_scope_unchanged: inbox scope has no record rows', $finds($inbox, 'task', $f['task']['A']), false);
    // A raw scope with no allowed_modules key (tests/search/run.php style) filters no source types.
    $raw = ['tenant_id' => null, 'include_internal' => true, 'source_types' => ['task']];
    check('raw scope without allowed_modules still finds a task', $finds($raw, 'task', $f['task']['A']), true);
} finally {
    if ($f) gsFixturesDrop($conn, $f);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
