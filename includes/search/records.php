<?php
/**
 * Records that are not tickets, in the search corpus (Global Search).
 *
 * Tasks, changes, problems, contracts and projects each get ONE corpus row:
 * the record's title, and its text fields joined into a plain-text body. The
 * registry below is the only place that says which table, which columns and
 * which module a type belongs to, so the indexer, the backfill, the permission
 * clause and the results page cannot drift apart.
 *
 * WHEN IT RUNS
 * ------------
 * Each module's service calls searchIndexRecordSafe() after its own commit, and
 * so do the few writes that bypass the services. A missed call leaves a row
 * STALE, never LEAKY: who may see a record is judged on the live table at query
 * time (searchRecordVisibilityClause()), not on the copy taken here. The
 * System -> Search rebuild repairs anything stale.
 *
 * ⚠️ DELIBERATELY UNFILTERED, like searchIndexArticle(): rows are filtered when
 * someone searches, never when they are written.
 */

require_once __DIR__ . '/corpus.php';
require_once __DIR__ . '/indexer.php';   // SEARCH_INDEX_MAX_BODY

/**
 * The record types Global Search indexes besides tickets.
 *
 * type => table, title column, body columns (in order), the module that grants
 * access, the results-page group, and the entityLink() type.
 *
 * All five tables read a NULL tenant_id as the Default company (the same as
 * tickets), so every row is scoped with searchCorpusTicketScope().
 */
function searchRecordTypes(): array
{
    return [
        SEARCH_SOURCE_TASK => [
            'table' => 'tasks', 'title' => 'title', 'body' => ['description'],
            'module' => 'tasks', 'group' => 'tasks', 'link' => 'task',
        ],
        SEARCH_SOURCE_CHANGE => [
            'table' => 'changes', 'title' => 'title',
            'body' => ['description', 'reason_for_change', 'risk_evaluation', 'test_plan', 'rollback_plan',
                       'post_implementation_review', 'pir_lessons_learned', 'pir_follow_up'],
            'module' => 'changes', 'group' => 'changes', 'link' => 'change',
        ],
        SEARCH_SOURCE_PROBLEM => [
            'table' => 'problems', 'title' => 'title', 'body' => ['description', 'root_cause', 'workaround'],
            'module' => 'problems', 'group' => 'problems', 'link' => 'problem',
        ],
        SEARCH_SOURCE_CONTRACT => [
            'table' => 'contracts', 'title' => 'title', 'body' => ['description'],
            'module' => 'contracts', 'group' => 'contracts', 'link' => 'contract',
        ],
        SEARCH_SOURCE_PROJECT => [
            'table' => 'projects', 'title' => 'name',
            'body' => ['summary', 'goal', 'business_case', 'estimated_benefit', 'approval_notes', 'health_note'],
            'module' => 'projects', 'group' => 'projects', 'link' => 'project',
        ],
    ];
}

/**
 * The columns a table really has, so an install that has not run Database
 * Verification indexes what it can instead of failing. Cached per request.
 *
 * @param string $table  a table named in searchRecordTypes() - never user input
 * @return array<string,true>
 */
function searchRecordColumns(PDO $conn, string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cols = [];
        foreach ($conn->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
        $cache[$table] = $cols;
    }
    return $cache[$table];
}

/**
 * Index (or reindex) one record. A record that no longer exists has its row
 * removed instead.
 *
 * @param string $type  a key of searchRecordTypes(), e.g. 'change'
 * @param int $id  the record's id in its own table
 * @param int $maxBody  the most characters of each text field to index
 * @return bool  true when a row was written, false when the record is gone
 * @throws InvalidArgumentException for an unknown type
 */
function searchIndexRecord(PDO $conn, string $type, int $id, int $maxBody = SEARCH_INDEX_MAX_BODY): bool
{
    $def = searchRecordTypes()[$type] ?? null;
    if ($def === null) throw new InvalidArgumentException("Unknown search record type '$type'");
    if ($id <= 0) return false;

    $have = searchRecordColumns($conn, $def['table']);
    $cols = ['id', $def['title'], 'created_datetime'];
    foreach ($def['body'] as $c) if (isset($have[$c])) $cols[] = $c;
    // contracts.tenant_id arrives with Database Verification (3.5.0); before
    // that every contract is the Default company's.
    if (isset($have['tenant_id'])) $cols[] = 'tenant_id';

    $st = $conn->prepare("SELECT `" . implode('`,`', $cols) . "` FROM `{$def['table']}` WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        searchCorpusDelete($conn, $type, $id);
        return false;
    }

    $parts = [];
    foreach ($def['body'] as $c) {
        $t = searchCorpusPlainText(isset($r[$c]) ? (string)$r[$c] : '', $maxBody);
        if ($t !== '') $parts[] = $t;
    }

    $tenant = isset($r['tenant_id']) && $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null;
    [$tenantId, $scope] = searchCorpusTicketScope($tenant);

    searchCorpusUpsert($conn, [
        'source_type'     => $type,
        'source_id'       => $id,
        'ticket_id'       => null,
        'tenant_id'       => $tenantId,
        'tenant_scope'    => $scope,
        'is_internal'     => 0,
        'title'           => (string)$r[$def['title']],
        'body'            => implode("\n\n", $parts),
        'source_datetime' => $r['created_datetime'] ?? null,
    ]);
    return true;
}

/**
 * searchIndexRecord() for write paths: never throws, does nothing on an install
 * without the corpus. A search index that cannot be updated must never cost
 * anybody their save.
 *
 * @param string $type  a key of searchRecordTypes()
 * @param int $id  the record's id in its own table
 */
function searchIndexRecordSafe(PDO $conn, string $type, int $id): void
{
    try {
        if (defined('SEARCH_INDEX_FORCE_FAIL') && SEARCH_INDEX_FORCE_FAIL) {
            throw new RuntimeException('forced failure (test)');
        }
        if (!searchCorpusReady($conn)) return;
        searchIndexRecord($conn, $type, $id);
    } catch (Throwable $e) {
        error_log('[searchIndex] ' . $type . ' ' . $id . ': ' . $e->getMessage());
    }
}

/**
 * Remove one record's row, for delete paths. Never throws.
 *
 * @param string $type  a key of searchRecordTypes()
 * @param int $id  the record's id in its own table
 */
function searchUnindexRecordSafe(PDO $conn, string $type, int $id): void
{
    try {
        if (!searchCorpusReady($conn)) return;
        searchCorpusDelete($conn, $type, $id);
    } catch (Throwable $e) {
        error_log('[searchIndex] unindex ' . $type . ' ' . $id . ': ' . $e->getMessage());
    }
}
