<?php
declare(strict_types=1);

/**
 * The translation catalogues in language/*.po: read, compiled and checked.
 *
 * Functions only, so that the script (compile-po.php) and the unit suite use
 * the same ones. The checks are DRE-theme's (scripts/lib/po.mjs), which share
 * the glossary and the text domain; keep the two in step.
 */

namespace DRESeo\Scripts;

/**
 * The plural rule of Omeka core's French catalogue. Omeka merges every
 * module's catalogue into core's, and Laminas throws when two of them declare
 * a different number of plural forms: every French page fails. A catalogue
 * without plural entries declares none.
 */
const FRENCH_PLURALS = 'nplurals=3; plural=(n == 0 || n == 1) ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;';

/**
 * Every entry of a .po text, fuzzy and untranslated ones included.
 *
 * @return list<array{line:int,fuzzy:bool,context:?string,id:string,plural:?string,forms:list<string>}>
 */
function parsePo(string $text): array
{
    $entries = [];
    $entry = [];
    $field = null; // the field a continuation line extends
    $fuzzy = false;
    $start = 0;

    $flush = static function () use (&$entries, &$entry, &$field, &$fuzzy, &$start): void {
        if (isset($entry['msgid'])) {
            $forms = [];
            if (isset($entry['msgid_plural'])) {
                for ($n = 0; isset($entry['msgstr[' . $n . ']']); $n++) {
                    $forms[] = $entry['msgstr[' . $n . ']'];
                }
            } else {
                $forms[] = $entry['msgstr'] ?? '';
            }
            $entries[] = [
                'line' => $start,
                'fuzzy' => $fuzzy,
                'context' => $entry['msgctxt'] ?? null,
                'id' => $entry['msgid'],
                'plural' => $entry['msgid_plural'] ?? null,
                'forms' => $forms,
            ];
        }
        $entry = [];
        $field = null;
        $fuzzy = false;
    };

    foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
        $line = trim($line);
        if ($line === '') {
            $flush();
            continue;
        }
        if (str_starts_with($line, '#')) {
            // A comment starts the next entry; its flags may mark it fuzzy.
            if ($field !== null) {
                $flush();
            }
            if (str_starts_with($line, '#,') && preg_match('/\bfuzzy\b/', $line)) {
                $fuzzy = true;
            }
            continue;
        }
        if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+"(.*)"$/s', $line, $m)) {
            $startsEntry = $m[1] === 'msgctxt' || $m[1] === 'msgid';
            if ($startsEntry && (isset($entry['msgstr']) || isset($entry['msgstr[0]']))) {
                // A new entry with no blank line or comment before it.
                $flush();
            }
            if ($entry === []) {
                $start = $index + 1;
            }
            $field = $m[1];
            $entry[$field] = stripcslashes($m[2]);
        } elseif ($field !== null && preg_match('/^"(.*)"$/s', $line, $m)) {
            $entry[$field] .= stripcslashes($m[1]);
        }
    }
    $flush();

    return $entries;
}

/**
 * What a .mo stores for a .po text: the translated entries, keyed by the
 * msgid, "msgctxt\x04msgid" with a context, "msgid\0msgid_plural" for a plural
 * (whose value is its forms joined by NUL). The header is the entry under ''.
 *
 * @return array<string,string>
 */
function catalogue(string $text, string $locale): array
{
    $entries = [];
    $hasPlurals = false;
    foreach (parsePo($text) as $entry) {
        if ($entry['fuzzy'] || $entry['forms'] === [] || in_array('', $entry['forms'], true)) {
            continue;
        }
        $key = $entry['context'] !== null ? $entry['context'] . "\x04" . $entry['id'] : $entry['id'];
        if ($entry['plural'] !== null) {
            $key .= "\0" . $entry['plural'];
            $hasPlurals = true;
        }
        $entries[$key] = implode("\0", $entry['forms']);
    }
    // No header of its own: a minimal one. A translator's header always wins.
    $header = $entries[''] ?? "Project-Id-Version: DRE SEO\nMIME-Version: 1.0\n"
        . "Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n"
        . 'Language: ' . $locale . "\n";
    if (!$hasPlurals) {
        // A rule nothing uses can only conflict with another catalogue's.
        $header = (string) preg_replace('/^Plural-Forms:.*\n?/mi', '', $header);
    }
    $entries[''] = $header;

    return $entries;
}

/**
 * Serialise entries as a GNU .mo catalogue.
 *
 * @param array<string,string> $entries
 */
function compileMo(array $entries): string
{
    // The header is stored under the empty msgid and must sort first.
    ksort($entries, SORT_STRING);

    $count = count($entries);
    $originalsOffset = 28;
    $translationsOffset = $originalsOffset + $count * 8;
    $hashOffset = $translationsOffset + $count * 8;

    $ids = '';
    $strs = '';
    $idTable = '';
    $strTable = '';

    // Strings live after the (zero-length) hash table.
    $idsBase = $hashOffset;
    foreach ($entries as $id => $str) {
        $idTable .= pack('VV', strlen((string) $id), $idsBase + strlen($ids));
        $ids .= $id . "\0";
    }
    $strsBase = $idsBase + strlen($ids);
    foreach ($entries as $str) {
        $strTable .= pack('VV', strlen((string) $str), $strsBase + strlen($strs));
        $strs .= $str . "\0";
    }

    return pack(
        'VVVVVVV',
        0x950412de,          // magic (little endian)
        0,                   // revision
        $count,
        $originalsOffset,
        $translationsOffset,
        0,                   // hash table size — readers fall back to binary search
        $hashOffset
    ) . $idTable . $strTable . $ids . $strs;
}

/** The bytes of the .mo for one .po text. */
function compilePo(string $text, string $locale): string
{
    return compileMo(catalogue($text, $locale));
}

/**
 * The placeholders of a string, sorted: printf's as `<argument>$<type>`, so
 * that `%2$d … %1$s` equals `%s … %d`, and `{name}` as it is. A translation
 * that asks sprintf() for an argument the msgid does not have fails the page,
 * in that language only; one that drops a placeholder loses the value.
 *
 * @return list<string>
 */
function placeholders(string $text): array
{
    $found = [];
    $next = 1;
    preg_match_all('/%%|%(?:(\d+)\$)?[-+0]*\d*(?:\.\d+)?([bcdeEfFgGosuxX])/', $text, $printf, PREG_SET_ORDER);
    foreach ($printf as $match) {
        if ($match[0] !== '%%') {
            $found[] = ($match[1] !== '' ? (int) $match[1] : $next++) . '$' . $match[2];
        }
    }
    preg_match_all('/\{\w+\}/', $text, $named);
    $found = array_unique([...$found, ...$named[0]]);
    sort($found, SORT_STRING);

    return array_values($found);
}

/**
 * What is wrong with a catalogue, as messages naming `file:line`: a string
 * that is missing, untranslated, fuzzy, repeated or gone from the template; a
 * lost or invented placeholder; a plural rule that is not core's; and, in
 * French, spacing that lets a line start with a punctuation mark.
 *
 * @return list<string>
 */
function poProblems(string $template, string $text, string $file): array
{
    $problems = [];
    $wanted = [];
    foreach (parsePo($template) as $entry) {
        if ($entry['id'] !== '') {
            $wanted[$entry['id']] = $entry;
        }
    }
    $isFrench = preg_match('/^fr\b/', basename($file)) === 1;
    $seen = [];
    $header = '';
    $hasPlurals = false;
    foreach (parsePo($text) as $entry) {
        if ($entry['id'] === '') {
            $header = $entry['forms'][0] ?? '';
            continue;
        }
        $at = $file . ':' . $entry['line'] . '  ' . json_encode(mb_strimwidth($entry['id'], 0, 70, '…'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (isset($seen[$entry['id']])) {
            $problems[] = $at . ' is translated twice';
        }
        $seen[$entry['id']] = true;
        $hasPlurals = $hasPlurals || $entry['plural'] !== null;
        if (!isset($wanted[$entry['id']])) {
            $problems[] = $at . ' is not in template.pot';
            continue;
        }
        if ($entry['fuzzy'] || $entry['forms'] === [] || in_array('', $entry['forms'], true)) {
            $problems[] = $at . ' is not translated';
            continue;
        }
        $allowed = placeholders($entry['id'] . ($entry['plural'] !== null ? "\n" . $entry['plural'] : ''));
        foreach ($entry['forms'] as $form) {
            // A plural form may leave the count out ("one item").
            $used = placeholders($form);
            if ($entry['plural'] === null ? $used !== $allowed : array_diff($used, $allowed) !== []) {
                $problems[] = $at . sprintf(
                    ' has the placeholders %s, its translation %s',
                    $allowed !== [] ? implode(', ', $allowed) : 'none',
                    $used !== [] ? implode(', ', $used) : 'none'
                );
            }
            if ($isFrench && preg_match(FRENCH_SPACING, $form, $m)) {
                $problems[] = $at . ' has wrong spacing or a straight apostrophe at '
                    . json_encode($m[0], JSON_UNESCAPED_UNICODE);
            }
        }
    }
    foreach (array_keys($wanted) as $id) {
        if (!isset($seen[$id])) {
            $problems[] = $file . '  ' . json_encode($id, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' is missing';
        }
    }
    if ($isFrench && $hasPlurals && !str_contains($header, 'Plural-Forms: ' . FRENCH_PLURALS . "\n")) {
        $problems[] = $file . "  Plural-Forms must be core's: " . FRENCH_PLURALS;
    }

    return $problems;
}

/**
 * French typography a line break would spoil: U+00A0 before `:` and inside
 * `« »`, the narrow U+202F before `;`, `!`, `?` and `%`, and ’ for '.
 */
const FRENCH_SPACING = '/[^\x{00A0}]:(?=\s|$)|«[^\x{00A0}]|[^\x{00A0}]»|[^\x{202F}][;!?](?=\s|$)|[ \x{00A0}]%(?=\s|$)|\'/u';
