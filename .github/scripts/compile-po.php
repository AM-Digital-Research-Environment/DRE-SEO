<?php
declare(strict_types=1);

/**
 * Compiles language/*.po to the binary .mo catalogues Omeka loads at runtime
 * (config/module.config.php registers language/%s.mo with the translator).
 *
 * A tiny, dependency-free msgfmt: the GNU .mo format is a header, two string
 * tables and a (here empty) hash table. Written in PHP so the build works
 * anywhere the module's own test suite runs, without requiring gettext tools.
 * It follows msgfmt where a catalogue can go wrong: the catalogue's own header
 * is kept, an entry flagged fuzzy is left out, a msgctxt is stored as context,
 * and a plural entry keeps every form. It departs from msgfmt in one thing: a
 * catalogue without plural entries loses its Plural-Forms header, which would
 * only conflict with core's (see lib/po.php).
 *
 * The .mo is committed beside its source: Omeka never reads the .po, and the
 * release zip can only carry what is in the repository.
 *
 * Usage: php .github/scripts/compile-po.php [--check] [--root=DIR]
 *   (or `composer i18n` / `composer i18n:check`)
 *   --check writes nothing and exits non-zero when a catalogue is incomplete,
 *   breaks a placeholder or the typography, or its .mo is not what it compiles to.
 */

require __DIR__ . '/lib/po.php';

$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = substr($arg, 7);
    }
}

$problems = [];
$catalogues = glob($root . '/language/*.po') ?: [];
foreach ($catalogues as $po) {
    $locale = basename($po, '.po');
    $text = (string) file_get_contents($po);
    $compiled = DRESeo\Scripts\compilePo($text, $locale);
    $mo = $root . '/language/' . $locale . '.mo';
    if ($check) {
        $template = (string) file_get_contents($root . '/language/template.pot');
        array_push($problems, ...DRESeo\Scripts\poProblems($template, $text, 'language/' . $locale . '.po'));
        if (!is_file($mo) || file_get_contents($mo) !== $compiled) {
            $problems[] = 'language/' . $locale . '.mo is not what language/' . $locale . '.po compiles to — run composer i18n';
        }
        continue;
    }
    file_put_contents($mo, $compiled);
    fwrite(STDOUT, sprintf(
        "Compiled language/%s.mo (%d translated strings).\n",
        $locale,
        count(DRESeo\Scripts\catalogue($text, $locale)) - 1
    ));
}

if ($problems !== []) {
    fwrite(STDERR, implode("\n", $problems) . "\n");
    exit(1);
}
if ($catalogues === []) {
    fwrite(STDOUT, "No language/*.po catalogue to compile.\n");
} elseif ($check) {
    fwrite(STDOUT, sprintf("%d catalogue(s) complete and compiled.\n", count($catalogues)));
}
