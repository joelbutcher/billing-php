#!/usr/bin/env bash
# PostToolUse hook: format a PHP file the agent just wrote or edited, so formatting
# never fails the gate. Reads the hook's JSON on stdin; ignores non-PHP files.
set -euo pipefail

file=$(php -r '$in = json_decode(stream_get_contents(STDIN), true); echo $in["tool_input"]["file_path"] ?? "";')

case "$file" in
    *.php) ;;
    *) exit 0 ;;
esac

[ -f "$file" ] || exit 0

cd "${CLAUDE_PROJECT_DIR:-.}"
vendor/bin/mago fmt "$file" >/dev/null 2>&1 || true
