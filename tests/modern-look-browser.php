<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The Modern interface in a real browser: the pages most people see, light and
 * dark, checked for what a screenshot review used to catch by eye - so it can
 * run after every upstream merge.
 *
 *   FREEITSM_TEST_DATABASE=<this install's database> FREEITSM_TEST_URL=http://localhost \
 *   FREEITSM_SESS_DIR=/tmp CHROME_BIN=/usr/bin/chromium php tests/modern-look-browser.php
 *
 * Per page and mode: Modern is on and its stylesheets are linked; the header is
 * the plain surface (no module gradient) with the module's strip; the module's
 * name and every icon or label on the right of the header read on it (an
 * upstream add-on drawn white for the Classic bar would vanish); the brand
 * accent reads as text (>= 4.5:1, upstream uses it for links); checkboxes take
 * the brand colour; a focused button gets the brand ring; a dialog, where the
 * page has one, has Modern's corners.
 *
 * Turns Modern on with brand #0f766e (a dark brand: the hard case in dark mode)
 * and forges an admin session; both are put back / removed in `finally`.
 * Needs Chromium (see the run-dev notes); without it the test is skipped.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/support/ticket-workspace-browser.php';

$db = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)(getenv('FREEITSM_SESS_DIR') ?: sys_get_temp_dir()), '/');
if (!$db || !$base) { echo "(skipped: set FREEITSM_TEST_DATABASE and FREEITSM_TEST_URL)\n"; exit(0); }
$chrome = getenv('CHROME_BIN') ?: (is_file('/usr/bin/chromium') ? '/usr/bin/chromium' : '');
if ($chrome === '' || !is_file($chrome)) { echo "(skipped: no Chromium - set CHROME_BIN)\n"; exit(0); }

$conn = connectToDatabase();
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $db) { echo "Refused: config.php does not point at $db.\n"; exit(1); }

const ZZ_MODERN_PAGES = ['/', '/tickets/', '/change-management/', '/system/', '/asset-management/table.php', '/checklists/'];
const ZZ_MODERN_BRAND = '#0f766e';

// The checks, run inside each page. Returns [{label, pass, detail}].
$pageChecks = <<<'JS'
(async (mode) => {
    const root = document.documentElement;
    root.dataset.themeMode = mode;
    root.dataset.theme = mode;
    await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));
    const out = [], page = location.pathname + ' [' + mode + ']';
    const check = (label, pass, detail) => out.push({ label: page + ': ' + label, pass: !!pass, detail: detail ?? null });

    // Any computed colour (rgb(), rgba(), color(srgb ...)) -> [r, g, b, a] in 0..1.
    const probe = document.createElement('i');
    document.body.appendChild(probe);
    const rgba = c => {
        probe.style.color = ''; probe.style.color = c;
        const s = getComputedStyle(probe).color;
        let m = s.match(/color\(srgb ([\d.e-]+) ([\d.e-]+) ([\d.e-]+)(?: \/ ([\d.]+))?\)/);
        if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
        m = s.match(/rgba?\(([\d.]+), ([\d.]+), ([\d.]+)(?:, ([\d.]+))?\)/);
        return m ? [m[1] / 255, m[2] / 255, m[3] / 255, m[4] === undefined ? 1 : +m[4]] : [0, 0, 0, 1];
    };
    const lum = ([r, g, b]) => [r, g, b].map(v => v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
        .reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
    const over = (fg, bg) => fg.slice(0, 3).map((v, i) => v * fg[3] + bg[i] * (1 - fg[3]));
    const ratio = (fg, bg) => { const a = lum(over(rgba(fg), rgba(bg))), b = lum(rgba(bg)); return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05); };
    const token = n => getComputedStyle(root).getPropertyValue(n).trim();

    check('Modern is on', root.dataset.ui === 'modern');
    for (const sheet of ['modern-base.css', 'shell.css', 'content.css'])
        check(sheet + ' is linked', !!document.querySelector('link[href*="' + sheet + '"]'));

    const header = document.querySelector('.header, .landing-header');
    check('there is a header', !!header);
    if (header) {
        const hs = getComputedStyle(header);
        check('header is the plain surface', hs.backgroundImage === 'none' && ratio(hs.backgroundColor, token('--surface')) < 1.05, hs.backgroundImage.slice(0, 40) + ' ' + hs.backgroundColor);
        check('header carries the colour strip', /inset/.test(hs.boxShadow), hs.boxShadow.slice(0, 60));
        const title = header.querySelector('.module-title, h1');
        if (title && title.offsetParent) check('module name reads (>= 4.5)', ratio(getComputedStyle(title).color, hs.backgroundColor) >= 4.5, getComputedStyle(title).color);
        const dots = header.querySelector('.waffle-icon span');
        if (dots && dots.offsetParent) check('the launcher button shows (>= 3)', ratio(getComputedStyle(dots).backgroundColor, hs.backgroundColor) >= 3, getComputedStyle(dots).backgroundColor);
        const right = [...header.querySelectorAll('.header-right button, .header-right a')].filter(e => e.offsetParent && e.getBoundingClientRect().width > 0);
        const faint = right.filter(e => ratio(getComputedStyle(e).color, hs.backgroundColor) < 3)
            .map(e => (e.className || e.tagName) + ' ' + getComputedStyle(e).color);
        check('every header icon and label shows (>= 3)', faint.length === 0, faint.slice(0, 4));
    }

    const accent = token('--accent'), surface = token('--surface');
    check('brand accent reads as text (>= 4.5)', ratio(accent, surface) >= 4.5, accent + ' on ' + surface + ' = ' + ratio(accent, surface).toFixed(2));
    const box = document.createElement('input');
    box.type = 'checkbox'; document.body.appendChild(box);
    check('checkboxes take the brand colour', ratio(getComputedStyle(box).accentColor, accent) < 1.05, getComputedStyle(box).accentColor);
    box.remove();

    const btn = document.createElement('button');
    btn.textContent = 'ZZ'; document.body.appendChild(btn);
    btn.focus({ focusVisible: true });
    const fs = getComputedStyle(btn);
    check('a focused button gets the brand ring', !btn.matches(':focus-visible') || (fs.outlineStyle === 'solid' && ratio(fs.outlineColor, token('--accent-text')) < 1.05), fs.outlineStyle + ' ' + fs.outlineColor);
    btn.remove();

    const dialog = document.querySelector('.modal .modal-content');
    if (dialog) check('dialogs have Modern corners', parseFloat(getComputedStyle(dialog).borderTopLeftRadius) >= 10, getComputedStyle(dialog).borderTopLeftRadius);
    probe.remove();
    return JSON.stringify(out);
})
JS;

$keys = ['branding_interface', 'branding_brand_primary'];
$saved = [];
$sid = 'zzmodern' . bin2hex(random_bytes(6));
try {
    $get = $conn->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
    foreach ($keys as $k) { $get->execute([$k]); $saved[$k] = $get->fetchColumn(); }
    $set = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $set->execute(['branding_interface', 'modern']);
    $set->execute(['branding_brand_primary', ZZ_MODERN_BRAND]);

    $admin = (int)$conn->query("SELECT id FROM analysts WHERE username = 'admin'")->fetchColumn();
    if (!$admin) throw new RuntimeException('No admin analyst on this install.');
    file_put_contents("$sessDir/sess_$sid", 'analyst_id|i:' . $admin . ';analyst_username|s:5:"admin";analyst_name|s:5:"Admin";csrf_token|s:1:"x";');

    putenv('CHROME_BIN=' . $chrome);
    $exit = ticketWorkspaceBrowser(['index.html' => '<!doctype html><title>start</title>'], ['verify' => function (string $ws) use ($base, $sid, $pageChecks): array {
        $all = [];
        try {
            cdpEvaluate($ws, '', 10, ['method' => 'Network.setCookie', 'params' => ['name' => 'PHPSESSID', 'value' => $sid, 'url' => $base . '/']]);
            foreach (ZZ_MODERN_PAGES as $path) {
                cdpEvaluate($ws, '', 15, ['method' => 'Page.navigate', 'params' => ['url' => $base . $path]]);
                foreach (['light', 'dark'] as $mode) {
                    // Wait for the new document; an evaluation on the old one is
                    // destroyed by the navigation, so try again.
                    $wait = 'new Promise(r => { const t = setInterval(() => { if (location.pathname === ' . json_encode($path)
                          . ' && document.readyState === "complete") { clearInterval(t); r((' . $pageChecks . ')(' . json_encode($mode) . ')); } }, 100); })';
                    $json = null; $error = null;
                    for ($try = 0; $try < 5 && $json === null; $try++) {
                        try { $json = cdpEvaluate($ws, $wait, 30); } catch (RuntimeException $e) { $error = $e->getMessage(); usleep(300000); }
                    }
                    $checks = $json === null ? null : json_decode($json, true);
                    if (!is_array($checks)) $checks = [['label' => "$path [$mode]: page loaded", 'pass' => false, 'detail' => $error]];
                    array_push($all, ...$checks);
                }
            }
        } finally {
            try { cdpEvaluate($ws, '', 5, ['method' => 'Browser.close', 'params' => []]); } catch (Throwable $ignored) {}
        }
        return $all;
    }]);
} finally {
    $put = $conn->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?');
    $del = $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?');
    foreach ($saved as $k => $v) {
        if ($v === false) $del->execute([$k]); else $put->execute([$v, $k]);
    }
    @unlink("$sessDir/sess_$sid");
}
exit($exit ?? 1);
