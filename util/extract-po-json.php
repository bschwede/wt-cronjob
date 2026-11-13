#!/usr/bin/env php
<?php
// Extracts translations from a PO file into a flat JSON map { msgid: msgstr }.
// Used as a pre-step for generating DE doc fragments (cron-jobs).
//
// Usage: php util/extract-po-json.php [po-file]
// Default po-file: resources/lang/de.po
// Output: stdout (JSON)

declare(strict_types=1);

$po_file = $argv[1] ?? dirname(__DIR__) . '/resources/lang/de.po';

if (!file_exists($po_file)) {
    fwrite(STDERR, "ERROR: PO file not found: {$po_file}\n");
    exit(1);
}

$content = (string) file_get_contents($po_file);
$map = [];

// Split into entries (blank-line separated).
$entries = preg_split('/\n\s*\n/', $content);

foreach ($entries as $entry) {
    $entry = trim($entry);
    if ($entry === '' || str_starts_with($entry, '#')) {
        continue;
    }

    $msgid = extract_po_string($entry, 'msgid');
    $msgstr = extract_po_string($entry, 'msgstr');

    if ($msgid === null || $msgid === '' || $msgstr === null || $msgstr === '') {
        continue;
    }

    $map[$msgid] = $msgstr;
}

echo json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

/**
 * Extract a (potentially multi-line) PO string value.
 * Handles: msgid "single line"
 *          msgid ""\n"line1"\n"line2"
 */
function extract_po_string(string $entry, string $key): ?string {
    // Find the key at the start of a line.
    if (!preg_match('/^' . $key . '\s+"(.*)"/m', $entry, $first)) {
        // Try without leading space (key at position 0).
        if (!preg_match('/^' . $key . '"(.*)"/m', $entry, $first)) {
            return null;
        }
    }

    $parts = [$first[1]];

    // Collect continuation lines: quoted strings on subsequent lines
    // that belong to this entry (before the next msgid/msgstr keyword).
    $lines = explode("\n", $entry);
    $in_string = true;
    $found_key = false;

    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if (!$found_key) {
            if (str_starts_with($trimmed, $key . ' ') || str_starts_with($trimmed, $key . '"')) {
                $found_key = true;
            }
            continue;
        }
        if ($in_string) {
            // Stop at the next directive (msgid, msgstr, msgid_plural, etc.)
            if (preg_match('/^(msgid|msgstr|msgid_plural|msgstr\[\d+\]|msgctxt|#,)\b/', $trimmed)) {
                break;
            }
            // Continuation: a quoted string line.
            if (str_starts_with($trimmed, '"')) {
                $parts[] = (string) substr($trimmed, 1, -1);
            } elseif ($trimmed === '') {
                break;
            }
        }
    }

    $result = implode('', $parts);

    // Unescape PO string escapes.
    return stripcslashes($result);
}
