#!/bin/bash
# Pre-commit: i18n POT + PHPStan + PHP-Tests
#
# Install (recommended, keeps the module the source of truth):
#   ln -sf "$(pwd)/util/pre-commit.sh" "$(git rev-parse --show-toplevel)/.git/hooks/pre-commit"
# Manual fallback (a copy - resolved via the git repo root):
#   cp util/pre-commit.sh .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
#
# WT_ROOT (optional): point the Webtrees context (vendor/autoload.php) at a
# different install, e.g. when the module is bind-mounted somewhere without a
# sibling webtrees vendor/. Default: two levels above the module root.

module_root() {
    local real
    real="$(realpath "${BASH_SOURCE[0]}" 2>/dev/null || true)"
    if [[ -n "$real" && "$(basename "$real")" == "pre-commit.sh" \
          && "$(basename "$(dirname "$real")")" == "util" ]]; then
        dirname "$(dirname "$real")"
    else
        git rev-parse --show-toplevel
    fi
}

ROOT="$(module_root)"
if [[ -z "$ROOT" || ! -f "$ROOT/latest-version.txt" ]]; then
    echo "✗ module root not resolved (expected latest-version.txt at: ${ROOT:-<none>})"
    exit 1
fi
cd "$ROOT" || exit 1

# Webtrees context: default two levels up from the module, overridable.
WT="${WT_ROOT:-$(cd "$ROOT/../.." && pwd)}"
if [[ ! -f "$WT/vendor/autoload.php" ]]; then
    echo "✗ No Webtrees context found ($WT/vendor/autoload.php fehlt)."
    echo "  Commit must be run on the bind-mount path, e.g.:"
    echo "  cd /path/to/webtrees/modules_v4/cronjob && git commit -m \"...\""
    echo "  or: WT_ROOT=/path/to/webtrees git commit -m \"...\""
    exit 1
fi

echo "→ i18n POT up-to-date?"
util/check-pot.sh || exit 1

# PHPStan (only if vendor/ is installed)
if [[ -f "vendor/bin/phpstan" ]]; then
    echo "→ PHPStan..."
    vendor/bin/phpstan analyse -c phpstan.neon --error-format=table || exit 1
else
    echo "→ PHPStan: skip (vendor/ not installed – run composer install)"
fi

echo "→ PHP-Tests..."
for f in tests/test-*.php; do
    php "$f" || exit 1
done

echo "✓ Pre-commit checks passed."
