<?php
declare(strict_types=1);

/**
 * Translation tool.
 *   php tests/l10n.php          check every l10n/<lang>.json against the strings in the code, then write l10n/<lang>.js
 *   php tests/l10n.php --check  only check (used by CI); fails on missing strings or out-of-date .js files
 *   php tests/l10n.php --keys   print an empty translation file with every string (for translators)
 *
 * Strings are English source text in t()/n() calls: PHP $l->t('…'), L::t('…'), ->n('…', '…'),
 * and JavaScript t('signme', '…'), n('signme', '…', '…'). Only single-quoted literals are picked up.
 */

$root = dirname(__DIR__);
$mode = $argv[1] ?? '';
$lit = "'((?:[^'\\\\]|\\\\.)*)'";
$un = fn(string $s): string => str_replace(["\\'", '\\\\'], ["'", '\\'], $s);

$singles = [];
$plurals = [];
$files = array_merge(
    glob("$root/lib/*/*.php"), glob("$root/lib/*/*/*.php"), glob("$root/templates/*.php"),
    glob("$root/js/*.js"), glob("$root/js/modules/*.mjs")
);
foreach ($files as $f) {
    $src = file_get_contents($f);
    $rel = substr($f, strlen($root) + 1);
    if (str_ends_with($f, '.php')) {
        preg_match_all("/(?:->|L::)t\\(\\s*$lit/", $src, $m);
        foreach ($m[1] as $s) $singles[$un($s)][] = $rel;
        preg_match_all("/(?:->|L::)n\\(\\s*$lit\\s*,\\s*$lit/", $src, $m, PREG_SET_ORDER);
    } else {
        preg_match_all("/\\bt\\(\\s*'signme'\\s*,\\s*$lit/", $src, $m);
        foreach ($m[1] as $s) $singles[$un($s)][] = $rel;
        preg_match_all("/\\bn\\(\\s*'signme'\\s*,\\s*$lit\\s*,\\s*$lit/", $src, $m, PREG_SET_ORDER);
    }
    foreach ($m as $p) $plurals['_' . $un($p[1]) . '_::_' . $un($p[2]) . '_'] = [$un($p[1]), $un($p[2])];
}
ksort($singles);
ksort($plurals);

if ($mode === '--keys') {
    $out = [];
    foreach ($singles as $k => $_) $out[$k] = '';
    foreach ($plurals as $k => $_) $out[$k] = ['', ''];
    echo json_encode(['translations' => $out, 'pluralForm' => 'nplurals=2; plural=(n != 1);'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

/** Placeholders that must survive translation: %s, %1$s, %n, {name}. */
$holders = function (string $s): array {
    preg_match_all('/%(?:\d+\$)?[sdn]|\{[a-zA-Z]+\}/', $s, $m);
    $h = $m[0];
    sort($h);
    return $h;
};

$fail = 0;
$langs = glob("$root/l10n/*.json");
printf("%d strings, %d plurals, %d languages\n", count($singles), count($plurals), count($langs));
foreach ($langs as $jf) {
    $lang = basename($jf, '.json');
    $data = json_decode(file_get_contents($jf), true);
    if (!is_array($data) || !isset($data['translations'], $data['pluralForm'])) {
        echo "$lang: not valid JSON with translations and pluralForm\n";
        $fail++;
        continue;
    }
    $tr = $data['translations'];
    preg_match('/nplurals=(\d+)/', $data['pluralForm'], $np);
    $nplurals = (int) ($np[1] ?? 2);
    $problems = [];
    foreach ($singles as $k => $where) {
        if (!isset($tr[$k]) || !is_string($tr[$k]) || $tr[$k] === '') { $problems[] = "missing: $k"; continue; }
        if ($holders($k) !== $holders($tr[$k])) $problems[] = "placeholders differ: $k";
    }
    foreach ($plurals as $k => [$one, $many]) {
        $v = $tr[$k] ?? null;
        if (!is_array($v) || count($v) !== $nplurals || in_array('', $v, true)) { $problems[] = "missing or wrong plural count ($nplurals): $k"; continue; }
        foreach ($v as $form) {
            $want = array_values(array_diff($holders($many), ['%n']));
            $got = array_values(array_diff($holders($form), ['%n']));
            if ($want !== $got) $problems[] = "placeholders differ: $k";
        }
    }
    $unused = array_diff(array_keys($tr), array_keys($singles), array_keys($plurals));
    foreach ($unused as $k) $problems[] = "unused: $k";
    $js = 'OC.L10N.register(' . "\n    \"signme\",\n    " . json_encode($tr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ",\n" . '"' . $data['pluralForm'] . "\");\n";
    $jsFile = "$root/l10n/$lang.js";
    if ($mode === '--check') {
        if (!is_file($jsFile) || file_get_contents($jsFile) !== $js) $problems[] = "l10n/$lang.js is out of date: run php tests/l10n.php";
    } else {
        file_put_contents($jsFile, $js);
    }
    $bad = array_filter($problems, fn($p) => !str_starts_with($p, 'unused'));
    printf("%-6s %s\n", $lang, $problems ? count($bad) . ' problems, ' . (count($problems) - count($bad)) . ' unused' : 'OK');
    foreach (array_slice($problems, 0, 15) as $p) echo "         $p\n";
    if ($bad) $fail++;
}
if ($fail) {
    echo "FAILED\n";
    exit(1);
}
echo "ALL PASSED\n";
