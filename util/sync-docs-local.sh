#!/usr/bin/env bash
# Sync generated doc fragments from the cronjob module to the wt-modules repo.
#
# Usage:
#   bash util/sync-docs-local.sh [--target=<dir>]
#
# Default target: ../wt-modules (sibling of the module)
#
# Artifacts generated:
#   1. i18n-de.json       (PO → JSON, prerequisite for DE fragments)
#   2. cron-jobs.md       (EN + DE, from cron-jobs.php manifest)
#   3. class-hierarchy.md (language-neutral, from src/ scan)
#
set -euo pipefail

MODULE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="$MODULE_DIR/../wt-modules"
if [[ ${1:-} == --target=* ]]; then
    TARGET="${1#--target=}"
fi

if [[ ! -d "$TARGET" ]]; then
    echo "ERROR: target directory not found: $TARGET" >&2
    exit 1
fi

TMPDIR_SYNC="$(mktemp -d)"
trap 'rm -rf "$TMPDIR_SYNC"' EXIT

changed=0
total=0

sync_artifact() {
    local src="$1" dst="$2"
    mkdir -p "$(dirname "$dst")"
    if [[ -f "$dst" ]] && diff -q "$src" "$dst" >/dev/null 2>&1; then
        echo "unchanged: $(basename "$dst")"
    else
        cp "$src" "$dst"
        echo "updated:   $(basename "$dst")"
        changed=$((changed + 1))
    fi
    total=$((total + 1))
}

cd "$MODULE_DIR"

# --- 1. DE i18n extraction (PO → JSON, prerequisite for DE fragments) ---
php util/extract-po-json.php > util/i18n-de.json
echo "generated: util/i18n-de.json"

# --- 2. cron-jobs fragment (EN + DE) ---
php util/generate-cron-jobs-doc.php > "$TMPDIR_SYNC/cron-jobs-en.md"
sync_artifact "$TMPDIR_SYNC/cron-jobs-en.md" "$TARGET/content/en/includes/cronjob/cron-jobs.md"

php util/generate-cron-jobs-doc.php --lang=de > "$TMPDIR_SYNC/cron-jobs-de.md"
sync_artifact "$TMPDIR_SYNC/cron-jobs-de.md" "$TARGET/content/de/includes/cronjob/cron-jobs.md"

# --- 3. class-hierarchy fragment (language-neutral, identical EN+DE) ---
php util/generate-class-hierarchy.php > "$TMPDIR_SYNC/class-hierarchy.md"
sync_artifact "$TMPDIR_SYNC/class-hierarchy.md" "$TARGET/content/en/includes/cronjob/class-hierarchy.md"
sync_artifact "$TMPDIR_SYNC/class-hierarchy.md" "$TARGET/content/de/includes/cronjob/class-hierarchy.md"

# --- Summary ---
echo ""
echo "Done: $changed/$total artifacts changed → $TARGET"
