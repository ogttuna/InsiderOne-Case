#!/usr/bin/env bash
# Stage 15 experiment (docs/PLAN.md, DECISIONS.md §24): a delivery is scheduled LEAD seconds ahead (90 by default)
# through the API, with the time given on an Istanbul clock. Then the whole stack is taken down and brought up again
# (containers recreated, volumes kept). Afterwards:
#
#   - the plan survived: the campaign's time, every message and every delayed job are still there;
#   - until the scheduled time the provider received no call at all (its own record, checked every 2 s);
#   - once the time came every message was sent, the first call no earlier than that time (the provider's clock and
#     the app's), and within the hour that starts at that time;
#   - the dashboard endpoint said "scheduled" before the time and "done" afterwards.
#
# With AB=1 (Stage 16, DECISIONS.md §25) the campaign has two variants, A and B, marked [A] and [B] in every text, and
# the run also checks that every message's variant is the same after the restart and after delivery as at approval,
# that each person has one variant on both channels, that the split is even within one person, and that the provider
# received each message with its own variant's text.
#
# Since Stage 17 (DECISIONS.md §26) every run also checks languages: the demo data has English speakers and people
# whose language is blank or unsupported. Every message's language is the one its person's locale gives (English for
# `en…`, Turkish otherwise), it is the same after the restart and after delivery as at approval, and the provider
# received each message in its language (every Turkish text says "deney", every English one "experiment").
#
# Usage, from the repository root (Docker running):
#
#   tests/Experiments/scheduled-restart.sh        # LEAD=120 for a longer wait; KEEP=1 leaves the stack running;
#                                                 # AB=1 for an A/B campaign
#
# Records: every run keeps what it saw in storage/experiments/scheduled-restart/<UTC time>/ (not in git): this output,
# the messages and jobs tables, the provider's store and the logs.
#
# Safety: as tests/Experiments/delivery-load.sh. Everything runs on the isolated end-to-end stack (compose.e2e.yaml,
# project campaign-composer-e2e), recreated from scratch; its services start only on that stack's own database
# server, and the script checks the same, and that no campaign exists yet, before its first write. The provider is
# the local mock: no real message is sent and no paid service is called.
set -euo pipefail
cd "$(dirname "$0")/../.."

PROJECT=campaign-composer-e2e
E2E=(docker compose -p "$PROJECT" -f compose.yaml -f compose.e2e.yaml)
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"
export E2E_SEEDER=DemoRecipientSeeder
# A provider without failures: only the time is under test here.
export PROVIDER_FAIL_RATE=0 PROVIDER_RATE_LIMITED_RATE=0 PROVIDER_LOSE_RATE=0 PROVIDER_SLOW_RATE=0 PROVIDER_REJECT_RATE=0
LEAD="${LEAD:-90}"
AB="${AB:-0}"
SUFFIX=""
KIND=""
if [ "$AB" = 1 ]; then SUFFIX=-ab; KIND=" with variants A and B"; fi

RECORDS="storage/experiments/scheduled-restart/$(date -u +%Y%m%dT%H%M%SZ)$SUFFIX"
mkdir -p "$RECORDS"
exec > >(tee "$RECORDS/output.txt") 2>&1
STARTED=0
FAILED=0

refuse() { echo "REFUSED: $1. Nothing was changed." >&2; exit 2; }
step() { echo; echo "== $*"; }
check() { if [ "$2" = "$3" ]; then echo "PASS  $1 ($2)"; else echo "FAIL  $1 (got $2, expected $3)"; FAILED=1; fi; }
sql() { "${E2E[@]}" exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -qAt' <<<"$1"; }
php_in_app() { "${E2E[@]}" exec -T -e APP_CONFIG_CACHE=/tmp/scheduled-restart-no-config-cache.php "$@" app php; }
# PHP code run in the app container (the host needs no PHP), with arguments as $argv[1…].
in_app() { "${E2E[@]}" exec -T app php -r "$1" -- "${@:2}"; }
state() { in_app 'echo json_decode(file_get_contents($argv[1]), true)["data"]["state"];' "http://localhost:8000/api/campaigns/$1/delivery"; }
provider_calls() { in_app '$s = json_decode(file_get_contents("http://mock-provider:8090/_stats"), true); echo $s["sms"]["calls"] + $s["email"]["calls"];'; }
save_records() {
    [ "$STARTED" = 1 ] || return 0
    for table in messages jobs; do
        sql "copy (select * from $table order by id) to stdout with csv header" >"$RECORDS/$table.csv" 2>/dev/null || true
    done
    docker cp "$("${E2E[@]}" ps -aq mock-provider)":/data "$RECORDS/provider" >/dev/null 2>&1 || true
    "${E2E[@]}" logs --no-color --timestamps app queue mock-provider >"$RECORDS/logs.txt" 2>&1 || true
    echo "records kept in $RECORDS"
}
cleanup() {
    save_records
    if [ "${KEEP:-0}" != 1 ]; then "${E2E[@]}" down -v --remove-orphans >/dev/null 2>&1 || true; fi
}

step "0. Guard: the commands address the isolated project"
[ "$("${E2E[@]}" config 2>/dev/null | head -n 1)" = "name: $PROJECT" ] || refuse "compose does not resolve to project $PROJECT"

step "1. Fresh isolated stack: demo dataset, provider without failures"
trap cleanup EXIT
"${E2E[@]}" down -v --remove-orphans >/dev/null 2>&1
"${E2E[@]}" up -d --build --wait app queue mock-provider fake-anthropic >/dev/null 2>&1
STARTED=1
echo "isolated database: $(sql "select current_setting('cluster_name') || ' / ' || current_database()"); recipients: $(sql 'select count(*) from recipients')"

step "2. A campaign$KIND approved through the API, scheduled ${LEAD} s ahead on an Istanbul clock"
read -r ID AT_UTC AT_EPOCH <<<"$(php_in_app -e LEAD="$LEAD" -e AB="$AB" <<'PHP' | tail -n 1
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Content;
use App\Generation\Draft;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Guard, before the first write: this is the isolated stack's database server, and it is fresh.
$cluster = (string) DB::scalar("select current_setting('cluster_name')");
if ($cluster !== getenv('E2E_DB_CLUSTER') || $cluster === '' || DB::table('campaigns')->exists()) {
    fwrite(STDERR, "REFUSED: connected to server [{$cluster}], expected [".getenv('E2E_DB_CLUSTER')."] with no campaigns.\n");
    exit(2);
}

$rule = SegmentRule::fromArray(['conditions' => [['type' => 'activity', 'event' => 'cart_add', 'happened' => true, 'within_days' => 365]]]);
// Turkish and English texts (Stage 17, DECISIONS.md §26): the demo data has English speakers too.
$draft = new Content(
    Draft::normalized('Merhaba {{first_name}}, planlı gönderim deneyi.', '{{first_name}}, planlı deney', "Merhaba {{first_name}},\n{{city}} için planlı deney e-postası."),
    Draft::normalized('Hi {{first_name}}, a scheduled delivery experiment.', '{{first_name}}, scheduled experiment', "Hi {{first_name}},\na scheduled experiment email for {{city}}."),
);
$variantB = null;
if (getenv('AB') === '1') {
    $draft = new Content(
        Draft::normalized('[A] Merhaba {{first_name}}, planlı A/B deneyi.', '[A] {{first_name}}, planlı deney', "[A] Merhaba {{first_name}},\n{{city}} için A varyantı deneyi."),
        Draft::normalized('[A] Hi {{first_name}}, a scheduled A/B experiment.', '[A] {{first_name}}, scheduled experiment', "[A] Hi {{first_name}},\nvariant A experiment for {{city}}."),
    );
    $variantB = new Content(
        Draft::normalized('[B] {{first_name}}, bu B varyantı deneyi.', '[B] Planlı deney, {{first_name}}', "[B] {{first_name}},\n{{city}} için B varyantı deneyi."),
        Draft::normalized('[B] {{first_name}}, this is the variant B experiment.', '[B] Scheduled experiment, {{first_name}}', "[B] {{first_name}},\nvariant B experiment for {{city}}."),
    );
}
$id = app(CampaignReview::class)->create('Planlı gönderim deneyi', $rule, $draft, $variantB)->id;

$base = 'http://localhost:8000/api/campaigns';
$version = Http::acceptJson()->get("{$base}/{$id}")->throw()->json('data.audience.version');
$at = CarbonImmutable::now()->addSeconds((int) getenv('LEAD'))->startOfSecond()->setTimezone('Europe/Istanbul');
$answer = Http::acceptJson()
    ->withHeaders(['Origin' => 'http://localhost:8000', 'Sec-Fetch-Site' => 'same-origin'])
    ->post("{$base}/{$id}/approval", ['revision' => 1, 'audience_version' => $version, 'scheduled_for' => $at->toIso8601String()]);
if ($answer->status() !== 200) {
    fwrite(STDERR, "Approval failed: {$answer->body()}\n");
    exit(1);
}
fwrite(STDERR, "sent scheduled_for={$at->toIso8601String()}, stored {$answer->json('data.scheduled_for')}\n");
echo $id, ' ', $answer->json('data.scheduled_for'), ' ', $at->getTimestamp(), "\n";
PHP
)"
TOTAL=$(sql "select count(*) from messages where campaign_id = $ID")
plan() { sql "select (select count(*) from messages where campaign_id = $ID and status = 'queued' and not_before = to_timestamp($AT_EPOCH)) || ' ' || (select count(*) from jobs where available_at = $AT_EPOCH) || ' ' || (select extract(epoch from scheduled_for)::bigint from campaigns where id = $ID)"; }
PLAN_BEFORE=$(plan)
echo "campaign $ID scheduled for $AT_UTC: $TOTAL messages; queued, delayed jobs, scheduled time: $PLAN_BEFORE"
# Every message's variant, as written at approval (A/B only).
variants() { sql "select md5(string_agg(id || ':' || coalesce(variant, '-'), ',' order by id)) from messages where campaign_id = $ID"; }
VARIANTS_BEFORE=$(variants)
# Every message's language, as written at approval (DECISIONS.md §26).
languages() { sql "select md5(string_agg(id || ':' || coalesce(language, '-'), ',' order by id)) from messages where campaign_id = $ID"; }
LANGUAGES_BEFORE=$(languages)
echo "languages at approval: $(sql "select string_agg(coalesce(language, '-') || ' ' || people || ' people', ', ' order by language) from (select language, count(distinct recipient_id) as people from messages where campaign_id = $ID group by language) l")"
if [ "$AB" = 1 ]; then
    echo "variants at approval: $(sql "select string_agg(variant || ' ' || people || ' people', ', ' order by variant) from (select variant, count(distinct recipient_id) as people from messages where campaign_id = $ID group by variant) v")"
fi
check "dashboard before the time" "$(state "$ID")" "scheduled"

step "3. The whole stack down and up again (containers recreated, volumes kept), before the time"
"${E2E[@]}" down --remove-orphans >/dev/null 2>&1
echo "down at $(date -u +%H:%M:%S), $((AT_EPOCH - $(date +%s))) s before the time"
"${E2E[@]}" up -d --wait app queue mock-provider fake-anthropic >/dev/null 2>&1
echo "up again at $(date -u +%H:%M:%S), $((AT_EPOCH - $(date +%s))) s before the time"
[ "$(date +%s)" -lt "$AT_EPOCH" ] || { echo "FAIL  the restart took past the scheduled time; run again with a larger LEAD"; exit 1; }
check "plan after the restart (queued messages, delayed jobs, scheduled time)" "$(plan)" "$PLAN_BEFORE"
[ "$AB" != 1 ] || check "every message's variant after the restart (hash)" "$(variants)" "$VARIANTS_BEFORE"
check "every message's language after the restart (hash)" "$(languages)" "$LANGUAGES_BEFORE"

step "4. Until the time: no call may reach the provider (checked every 2 s)"
# The last readings are the loop's own, each known to have finished before the time: a reading taken after the loop
# could land past the time (one docker exec takes about a second) and see sending that is already allowed.
checks=0
calls=0
dashboard=""
left="?"
while [ $(($(date +%s) + 2)) -lt "$AT_EPOCH" ]; do
    calls=$(provider_calls)
    dashboard=$(state "$ID")
    left=$((AT_EPOCH - $(date +%s)))
    [ "$calls" = 0 ] || { echo "FAIL  the provider received $calls calls $left s before the time"; FAILED=1; break; }
    checks=$((checks + 1))
    sleep 2
done
check "provider calls before the time ($checks checks, the last finished $left s before it)" "$calls" "0"
check "dashboard at the last check before the time" "$dashboard" "scheduled"

step "5. The time comes: waiting until every message is final"
deadline=$((AT_EPOCH + 300))
while [ "$(sql "select count(*) from messages where campaign_id = $ID and status in ('sent','failed','skipped','unknown')")" != "$TOTAL" ]; do
    [ "$(date +%s)" -lt "$deadline" ] || { echo "FAIL  not every message final 300 s after the time"; FAILED=1; break; }
    sleep 1
done
echo "all final $(($(date +%s) - AT_EPOCH)) s after the time"

step "6. Checks"
check "messages sent" "$(sql "select count(*) from messages where campaign_id = $ID and status = 'sent'")" "$TOTAL"
check "dashboard" "$(state "$ID")" "done"
FIRST=$(in_app '$s = json_decode(file_get_contents("http://mock-provider:8090/_stats"), true); echo min(array_filter([$s["sms"]["first_call"], $s["email"]["first_call"]]));')
echo "provider's first call: $FIRST; scheduled: $AT_UTC"
check "provider's first call not before the time (provider clock)" "$(in_app 'echo strtotime($argv[1]) >= (int) $argv[2] ? "yes" : "no";' "$FIRST" "$AT_EPOCH")" "yes"
check "app's first call not before the time (app clock)" "$(sql "select (min(created_at) >= to_timestamp($AT_EPOCH))::text from provider_calls")" "true"
check "provider accepted each message once" "$(in_app '$d = json_decode(file_get_contents("http://mock-provider:8090/v1/messages?limit=1000000"), true)["data"]; echo count($d), "/", count(array_unique(array_column($d, "idempotency_key")));')" "$TOTAL/$TOTAL"
check "every message finished within the hour from the time" "$(sql "select (max(finished_at) <= to_timestamp($AT_EPOCH) + interval '60 minutes')::text from messages where campaign_id = $ID")" "true"
check "every message's language after delivery (hash)" "$(languages)" "$LANGUAGES_BEFORE"
# The language a person's locale gives: the primary subtag, English for "en", Turkish for anything else (blank too).
check "messages whose language is not the one their person's locale gives" "$(sql "select count(*) from messages m join recipients r on r.id = m.recipient_id where m.campaign_id = $ID and m.language is distinct from (case when lower(split_part(replace(trim(coalesce(r.locale, '')), '_', '-'), '-', 1)) = 'en' then 'en' else 'tr' end)")" "0"
check "people per language (en, tr from a Turkish locale, tr from a blank or unsupported one)" "$(sql "select (count(distinct m.recipient_id) filter (where m.language = 'en') > 0 and count(distinct m.recipient_id) filter (where m.language = 'tr' and lower(r.locale) like 'tr%') > 0 and count(distinct m.recipient_id) filter (where m.language = 'tr' and lower(coalesce(r.locale, '')) not like 'tr%') > 0)::text from messages m join recipients r on r.id = m.recipient_id where m.campaign_id = $ID")" "true"
# The provider's records joined to ours by idempotency key: each text is in its message's language.
sql "copy (select idempotency_key, language from messages where campaign_id = $ID) to stdout with csv" >"$RECORDS/languages.csv"
check "provider records whose texts are in their message's language" "$("${E2E[@]}" exec -T app php -r '
    $ours = [];
    foreach (array_filter(explode("
", stream_get_contents(STDIN))) as $line) { [$key, $language] = explode(",", $line); $ours[$key] = $language; }
    $theirs = json_decode(file_get_contents("http://mock-provider:8090/v1/messages?limit=1000000"), true)["data"];
    $ok = 0;
    foreach ($theirs as $record) {
        [$word, $other] = ($ours[$record["idempotency_key"]] ?? "?") === "en" ? ["experiment", "deney"] : ["deney", "experiment"];
        $texts = array_filter([$record["subject"] ?? null, $record["body"]]);
        $ok += count($texts) === count(array_filter($texts, fn ($text) => str_contains($text, $word) && ! str_contains($text, $other))) ? 1 : 0;
    }
    echo $ok, "/", count($theirs);' <"$RECORDS/languages.csv")" "$TOTAL/$TOTAL"
if [ "$AB" = 1 ]; then
    check "every message's variant after delivery (hash)" "$(variants)" "$VARIANTS_BEFORE"
    check "people with more than one variant" "$(sql "select count(*) from (select recipient_id from messages where campaign_id = $ID group by recipient_id having count(distinct variant) <> 1) x")" "0"
    check "people per variant differ by at most one" "$(sql "select (max(n) - min(n) <= 1 and count(*) = 2)::text from (select count(distinct recipient_id) as n from messages where campaign_id = $ID group by variant) v")" "true"
    # The provider's records joined to ours by idempotency key: each text carries its own variant's mark.
    sql "copy (select idempotency_key, variant from messages where campaign_id = $ID) to stdout with csv" >"$RECORDS/variants.csv"
    check "provider records whose texts carry their message's variant mark" "$("${E2E[@]}" exec -T app php -r '
        $ours = [];
        foreach (array_filter(explode("
", stream_get_contents(STDIN))) as $line) { [$key, $variant] = explode(",", $line); $ours[$key] = strtoupper($variant); }
        $theirs = json_decode(file_get_contents("http://mock-provider:8090/v1/messages?limit=1000000"), true)["data"];
        $ok = 0;
        foreach ($theirs as $record) {
            $mark = "[".($ours[$record["idempotency_key"]] ?? "?")."]";
            $texts = array_filter([$record["subject"] ?? null, $record["body"]]);
            $ok += count($texts) === count(array_filter($texts, fn ($text) => str_starts_with($text, $mark))) ? 1 : 0;
        }
        echo $ok, "/", count($theirs);' <"$RECORDS/variants.csv")" "$TOTAL/$TOTAL"
fi

echo
if [ "$FAILED" = 0 ]; then echo "RESULT: PASS"; else echo "RESULT: FAIL"; exit 1; fi
