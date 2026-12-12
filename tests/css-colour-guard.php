<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Hard-coded colours in stylesheets may only go DOWN (discussion #363).
 *
 *   php tests/css-colour-guard.php            check against the baseline
 *   php tests/css-colour-guard.php --update   lower the baseline after a conversion
 *
 * A colour written into a stylesheet ignores dark mode, the palettes and System ->
 * Module colours. The way out is a token - var(--accent, #0078d4) - and a colour
 * there, as the var() fallback, is the approved pattern and is NOT counted. What
 * is counted is a colour value anywhere else: #hex, rgb(), rgba(), hsl(), hsla().
 *
 * Nobody has to convert everything at once. tests/baselines/css-colours.json holds
 * each stylesheet's count as it was; this fails if any file goes UP, and a new
 * stylesheet must start at zero. When a conversion lowers a count, run --update so
 * the lower number becomes the new ceiling (--update refuses while anything has
 * gone up).
 *
 * Not counted: assets/css/theme.css (where the colours ARE defined - it is the
 * palette), and third-party CSS (tinymce, vendor). No database, no web server.
 *
 * <style> blocks (#544): the CSS inside a <style> block in a page, a template or
 * HTML built by a script is counted the same way, per file, against
 * tests/baselines/style-block-colours.json - may only go down, a new file starts at
 * zero. The files are the font-size guard's (fontSizeScopeFiles() in
 * tests/support/font_size_scope.php), so emails, TinyMCE's iframe and the other
 * exceptions live in one place. Only what is inside <style> is counted, never the
 * rest of the file (colours in JS objects and PHP are not CSS), and PHP inside a
 * block (<?= $colour ?>) is not a literal. Inline style="" attributes are not
 * counted yet. Known limits, stable either way: a "<style>" written inside a PHP or
 * JS string is read up to its "</style>", and CSS built in a JS template literal
 * (.a{color:${c}}) is not parsed as a rule.
 *
 * @wiki UI-Style-Guide
 */
require __DIR__ . '/support/font_size_scope.php';
$root = dirname(__DIR__);
$baselineFile = "$root/tests/baselines/css-colours.json";
$styleBaselineFile = "$root/tests/baselines/style-block-colours.json";
$update = in_array('--update', $argv, true);

/** Colour values in a stylesheet that are not inside a var() - i.e. not a fallback. */
function cssHardCodedColours(string $css): int
{
    $css = preg_replace('#/\*.*?\*/#s', '', $css);             // comments
    // Blank out every var( ... ) including nested parentheses - a colour there is a fallback.
    $out = ''; $n = strlen($css);
    for ($i = 0; $i < $n; $i++) {
        if (substr_compare($css, 'var(', $i, 4, true) === 0) {
            $depth = 0;
            for ($j = $i + 3; $j < $n; $j++) {
                if ($css[$j] === '(') $depth++;
                elseif ($css[$j] === ')' && --$depth === 0) break;
            }
            $i = $j; $out .= ' ';
            continue;
        }
        $out .= $css[$i];
    }
    // Only declaration values: text after a ':' up to ';' or '}' inside a block. Selectors
    // (#id) and @rules are never values.
    $count = 0;
    if (preg_match_all('/\{([^{}]*)\}/', $out, $blocks)) {
        foreach ($blocks[1] as $body) {
            foreach (explode(';', $body) as $decl) {
                $p = strpos($decl, ':');
                if ($p === false) continue;
                $prop = strtolower(trim(substr($decl, 0, $p)));
                if (str_starts_with($prop, '--')) continue;           // defining a token is not using a colour
                $value = substr($decl, $p + 1);
                $count += preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\s*\(/i', $value);
            }
        }
    }
    return $count;
}

/**
 * The CSS inside a file's <style> blocks, joined. PHP tags inside a block become a
 * space: an echoed value is not a literal, and its braces and semicolons would
 * confuse the declaration parser. A closing tag written <\/style> inside a JS string
 * still closes the block.
 */
function styleBlockCss(string $text): string
{
    // A regex error (backtrack limit on a huge file) must fail the guard, never count as zero.
    $found = preg_match_all('#<style\b[^>]*>(.*?)<\\\\?/style\s*>#is', $text, $m);
    if ($found === false) throw new RuntimeException('Could not read <style> blocks: ' . preg_last_error_msg());
    if (!$found) return '';
    $css = preg_replace('/<\?(?:php|=)?.*?(?:\?>|$)/s', ' ', implode("\n", $m[1]));
    if ($css === null) throw new RuntimeException('Could not strip PHP from <style> blocks: ' . preg_last_error_msg());
    return $css;
}

$files = glob("$root/assets/css/*.css") ?: [];
$current = [];
foreach ($files as $f) {
    $name = basename($f);
    if ($name === 'theme.css') continue;
    $current[$name] = cssHardCodedColours((string)file_get_contents($f));
}
ksort($current);
$baseline = is_file($baselineFile) ? (json_decode((string)file_get_contents($baselineFile), true) ?: []) : [];

$pass = 0; $fail = 0; $lowered = [];
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? "  <- {$detail}" : '') . "\n"; }
}
echo "\nHard-coded colours in stylesheets\n" . str_repeat('=', 72) . "\n";
ok('control: the counter sees a colour outside var() and not one inside it',
   cssHardCodedColours('.a{color:#fff;background:var(--x, #000);border:1px solid rgba(0,0,0,.1)}#bad{--t:#abc}') === 2);
foreach ($current as $name => $n) {
    if (!array_key_exists($name, $baseline)) {
        ok("$name is new, so it starts with no hard-coded colours (use tokens)", $n === 0, "$n found");
        continue;
    }
    ok("$name has no more hard-coded colours than before ({$baseline[$name]})", $n <= $baseline[$name], "now $n");
    if ($n < $baseline[$name]) $lowered[$name] = [$baseline[$name], $n];
}
$total = array_sum($current);
echo "  $total hard-coded colours across " . count($current) . " stylesheets (baseline " . array_sum($baseline) . ").\n";
foreach ($lowered as $name => [$was, $now]) echo "  ↓ $name: $was -> $now - run with --update to lock that in.\n";

// <style> blocks in pages, templates and script-built HTML (#544).
$styleCurrent = [];
foreach (fontSizeScopeFiles($root) as $rel) {
    if (str_ends_with($rel, '.css')) continue;                 // stylesheets are counted above
    $css = styleBlockCss((string)file_get_contents("$root/$rel"));
    if ($css === '') continue;
    $n = cssHardCodedColours($css);
    if ($n) $styleCurrent[$rel] = $n;
}
ksort($styleCurrent);
$styleBaseline = is_file($styleBaselineFile) ? (json_decode((string)file_get_contents($styleBaselineFile), true) ?: []) : [];
$styleLowered = [];
echo "\nHard-coded colours in <style> blocks\n" . str_repeat('=', 72) . "\n";
ok('control: only the CSS inside <style> is counted, not PHP or JS around it, nor PHP inside it',
   cssHardCodedColours(styleBlockCss("<?php \$c = '#fff'; ?><style>.a{color:#123456;background:<?= \$c ?>}</style><script>x={color:'#000'};h='<style>.b{color:rgb(1,2,3)}<\\/style>'</script>")) === 2);
ok('control: an email file is out of scope', !in_array('includes/sla_notifications.php', fontSizeScopeFiles($root), true));
// The very first --update writes this baseline (as it did for stylesheets); after that it only locks in a fall.
$styleFirstRun = $update && !is_file($styleBaselineFile);
foreach ($styleCurrent as $rel => $n) {
    if ($styleFirstRun) continue;
    $was = $styleBaseline[$rel] ?? 0;
    ok($was ? "$rel has no more hard-coded colours in <style> than before ($was)" : "$rel has no hard-coded colours in <style> (use tokens)",
       $n <= $was, "now $n");
    if ($n < $was) $styleLowered[$rel] = [$was, $n];
}
foreach ($styleBaseline as $rel => $was) if (!isset($styleCurrent[$rel]) && is_file("$root/$rel")) $styleLowered[$rel] = [$was, 0];
echo "  " . array_sum($styleCurrent) . " hard-coded colours in <style> blocks across " . count($styleCurrent) . " files (baseline " . array_sum($styleBaseline) . ").\n";
foreach ($styleLowered as $rel => [$was, $now]) echo "  ↓ $rel: $was -> $now - run with --update to lock that in.\n";

if ($update) {
    // The very first run has no baseline to compare with: it writes one. After that,
    // --update only ever locks in a fall.
    if ($fail && $baseline) { echo "\nNot updating the baseline: something went UP.\n"; exit(1); }
    @mkdir(dirname($baselineFile), 0755, true);
    file_put_contents($baselineFile, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($styleBaselineFile, json_encode($styleCurrent, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "\nBaselines written: $baselineFile, $styleBaselineFile\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
