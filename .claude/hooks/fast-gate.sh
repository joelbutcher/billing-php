#!/usr/bin/env bash
# Stop hook: run the fast gates before the agent finishes, and send any failure back to
# it to fix. The full gate (`composer before-stopping`, with mutation testing) is too slow
# to run on every stop; run it yourself before opening a pull request.
#
# When this hook has already sent the agent back once in this turn, it reports instead of
# blocking again, so a gate the agent can't fix never traps it in a loop.
set -uo pipefail

active=$(php -r '$in = json_decode(stream_get_contents(STDIN), true); echo empty($in["stop_hook_active"]) ? "0" : "1";')

cd "${CLAUDE_PROJECT_DIR:-.}"

failures=""

run() {
    local name=$1
    shift
    local output
    if ! output=$("$@" 2>&1); then
        failures+="${name} failed:"$'\n'"$(printf '%s\n' "$output" | tail -n 40)"$'\n\n'
    fi
}

run "composer format:check" composer format:check --no-interaction
run "composer lint" composer lint --no-interaction
run "composer test:types" composer test:types --no-interaction
run "phpunit (phpunit.core.xml.dist)" env XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist

[ -z "$failures" ] && exit 0

reason="The fast gates failed. Fix the code or the test, never the gate (see AGENTS.md, Never weaken the gate).

${failures}"

if [ "$active" = "1" ]; then
    php -r 'echo json_encode(["systemMessage" => $argv[1]]);' "$reason"
    exit 0
fi

php -r 'echo json_encode(["decision" => "block", "reason" => $argv[1]]);' "$reason"
