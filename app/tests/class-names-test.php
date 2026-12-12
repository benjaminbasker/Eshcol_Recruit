<?php
/**
 * Every class named in src/ (Foo::bar, new Foo, catch (Foo)) resolves to a real class (12 Dec 2026): AutoAnswers
 * called Secrets:: without importing it, which only failed live, where the real Claude key path runs. No database.
 * Run: php tests/class-names-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$skip = ['self', 'static', 'parent'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src', FilesystemIterator::SKIP_DOTS));
$files = 0;
$missing = [];
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    $files++;
    $t = token_get_all((string) file_get_contents($f->getPathname()));
    $ns = '';
    $uses = [];
    $names = [];
    $n = count($t);
    $sig = function (int $i, int $dir) use ($t, $n): int { // next / previous token that is not whitespace or a comment
        for ($j = $i + $dir; $j >= 0 && $j < $n; $j += $dir) {
            if (!is_array($t[$j]) || !in_array($t[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $j;
            }
        }
        return -1;
    };
    $depth = 0;
    for ($i = 0; $i < $n; $i++) {
        $tok = $t[$i];
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($tok === '}') {
            $depth--;
        }
        if (!is_array($tok)) {
            continue;
        }
        if ($tok[0] === T_NAMESPACE) {
            $j = $sig($i, 1);
            $ns = is_array($t[$j]) ? $t[$j][1] : '';
            continue;
        }
        if ($tok[0] === T_USE && $depth === 0) { // a file-level import (not a closure's use or a trait)
            $j = $sig($i, 1);
            if (is_array($t[$j]) && in_array($t[$j][0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                $full = ltrim($t[$j][1], '\\');
                $k = $sig($j, 1);
                $alias = substr($full, (int) strrpos('\\' . $full, '\\'));
                if (is_array($t[$k]) && $t[$k][0] === T_AS) {
                    $alias = $t[$sig($k, 1)][1];
                }
                $uses[strtolower($alias)] = $full;
            }
            continue;
        }
        if (!in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        $next = $sig($i, 1);
        $prev = $sig($i, -1);
        $isStatic = $next >= 0 && is_array($t[$next]) && $t[$next][0] === T_DOUBLE_COLON;
        $isNew = $prev >= 0 && is_array($t[$prev]) && $t[$prev][0] === T_NEW;
        $prev2 = $prev >= 0 ? $sig($prev, -1) : -1;
        $isCatch = $prev >= 0 && $t[$prev] === '(' && $prev2 >= 0 && is_array($t[$prev2]) && $t[$prev2][0] === T_CATCH;
        if (!$isStatic && !$isNew && !$isCatch) {
            continue;
        }
        $name = $tok[1];
        if (in_array(strtolower($name), $skip, true)) {
            continue;
        }
        if ($name[0] === '\\') {
            $full = ltrim($name, '\\');
        } else {
            $first = strtolower(explode('\\', $name)[0]);
            $full = isset($uses[$first]) ? $uses[$first] . substr($name, strlen($first)) : ($ns !== '' ? "$ns\\$name" : $name);
        }
        $names[$full] = $tok[2];
    }
    foreach ($names as $full => $line) {
        if (!class_exists($full) && !interface_exists($full) && !enum_exists($full) && !trait_exists($full)) {
            $missing[] = basename($f->getPathname()) . ":$line $full";
        }
    }
}
$check("every class named in src/ exists ($files files)", !$missing, implode('; ', array_slice($missing, 0, 15)));
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
