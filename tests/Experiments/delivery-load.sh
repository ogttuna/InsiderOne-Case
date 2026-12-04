#!/usr/bin/env bash
# Stages 8, 10 and 11 experiment (docs/PLAN.md, DECISIONS.md §17-§19): the whole demo dataset is sent by two
# campaigns at once, through a provider that fails, answers 429, answers slowly and loses answers, while workers are
# killed with SIGKILL and the app and the workers are restarted. Afterwards:
#
#   - every message is final, and none reached the provider twice (by key, and by campaign + address + channel);
#   - the database and the provider agree: every "sent" message was accepted, no "failed" or "skipped" one was;
#   - consent withdrawn after approval: no such message was accepted once calls already under way at that moment
#     could have finished (consent is checked right before each call; GRACE seconds later nothing may arrive);
#   - the provider never saw more than 100 calls on a channel within any one second (its own measurement).
#
# Usage, from the repository root (Docker running):
#
#   tests/Experiments/delivery-load.sh            # KEEP=1 leaves the isolated stack running afterwards
#
# Records: every run keeps what it saw in storage/experiments/delivery-load/<UTC time>/ (not in git) before the stack
# is removed, whether the checks pass or not: this output, the messages, jobs and failed jobs tables, the provider's
# store (accepted messages and every call it received) and the logs of the app, the workers and the provider.
#
# Safety: everything runs on the isolated end-to-end stack (compose.e2e.yaml, project campaign-composer-e2e), which
# has its own database and provider volumes and is recreated from scratch here. Its services refuse to start unless
# they are connected to that stack's own database server (docker/e2e/assert-isolated-database.php). Before its own
# first write the script checks the same, and that the database holds no campaign yet. The development stack and its
# data are never touched.
set -euo pipefail
cd "$(dirname "$0")/../.."

PROJECT=campaign-composer-e2e
E2E=(docker compose -p "$PROJECT" -f compose.yaml -f compose.e2e.yaml)
export HOST_UID="${HOST_UID:-$(id -u)}" HOST_GID="${HOST_GID:-$(id -g)}"
export E2E_SEEDER=DemoRecipientSeeder
export QUEUE_WORKERS="${QUEUE_WORKERS:-4}"
# The provider's failure mix (docker/mock-provider/provider.mjs). Slow answers take 5 s, longer than the sender's
# 3 s timeout: the message is stored after the sender has given up on the answer.
export PROVIDER_FAIL_RATE="${PROVIDER_FAIL_RATE:-0.15}"
export PROVIDER_RATE_LIMITED_RATE="${PROVIDER_RATE_LIMITED_RATE:-0.005}"
export PROVIDER_RETRY_AFTER_SECONDS="${PROVIDER_RETRY_AFTER_SECONDS:-1}"
export PROVIDER_LOSE_RATE="${PROVIDER_LOSE_RATE:-0.05}"
export PROVIDER_SLOW_RATE="${PROVIDER_SLOW_RATE:-0.01}"
export PROVIDER_REJECT_RATE="${PROVIDER_REJECT_RATE:-0.005}"
WITHDRAWN=25 # recipients whose SMS consent is withdrawn right after the approval
GRACE=10     # seconds a call that started before the withdrawal may still take (slot wait, 5 s slow answer, lookup)

RECORDS="storage/experiments/delivery-load/$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$RECORDS"
exec > >(tee "$RECORDS/output.txt") 2>&1
STARTED=0

refuse() { echo "REFUSED: $1. Nothing was changed." >&2; exit 2; }
step() { echo; echo "== $*"; }
sql() { "${E2E[@]}" exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -qAt' <<<"$1"; }
php_in_app() { "${E2E[@]}" exec -T -e APP_CONFIG_CACHE=/tmp/delivery-load-no-config-cache.php "$@" app php; }
# The dashboard's endpoint, as the screen sees it: "<state> <final>/<total>".
report() {
    "${E2E[@]}" exec -T app php -r '$d = json_decode(file_get_contents("http://localhost:8000/api/campaigns/'"$1"'/delivery"), true)["data"];
        echo $d["state"], " ", $d["total"] - $d["pending"], "/", $d["total"];'
}
finished() { sql "select count(*) filter (where status in ('sent','failed','skipped','unknown')) || '/' || count(*) from messages"; }
save_records() {
    [ "$STARTED" = 1 ] || return 0
    for table in messages jobs failed_jobs; do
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

step "1. Fresh isolated stack: demo dataset, $QUEUE_WORKERS workers, provider failures fail=$PROVIDER_FAIL_RATE 429=$PROVIDER_RATE_LIMITED_RATE lose=$PROVIDER_LOSE_RATE slow=$PROVIDER_SLOW_RATE reject=$PROVIDER_REJECT_RATE"
trap cleanup EXIT
"${E2E[@]}" down -v --remove-orphans >/dev/null 2>&1
"${E2E[@]}" up -d --build --wait app queue mock-provider fake-anthropic >/dev/null 2>&1
STARTED=1
echo "isolated database: $(sql "select current_setting('cluster_name') || ' / ' || current_database()"); recipients: $(sql 'select count(*) from recipients')"

step "2. Two campaigns that together cover everyone, approved through the API at the same moment"
IDS=$(php_in_app <<'PHP' | tail -n 1
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Content;
use App\Generation\Draft;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Guard, before the first write: this is the isolated stack's database server, and it is fresh.
$cluster = (string) DB::scalar("select current_setting('cluster_name')");
if ($cluster !== getenv('E2E_DB_CLUSTER') || $cluster === '' || DB::table('campaigns')->exists()) {
    fwrite(STDERR, "REFUSED: connected to server [{$cluster}], expected [".getenv('E2E_DB_CLUSTER')."] with no campaigns.\n");
    exit(2);
}

$review = app(CampaignReview::class);
// Turkish and English texts (Stage 17, DECISIONS.md §26): the demo data has English speakers too.
$draft = new Content(
    Draft::normalized(
        'Merhaba {{first_name}}, bu bir yük deneyi mesajıdır.',
        '{{first_name}}, yük deneyi',
        "Merhaba {{first_name}} {{last_name}},\n{{city}} için yük deneyi e-postası.",
    ),
    Draft::normalized(
        'Hi {{first_name}}, this is a load experiment message.',
        '{{first_name}}, load experiment',
        "Hi {{first_name}} {{last_name}},\na load experiment email for {{city}}.",
    ),
);
$ids = [];
foreach ([true, false] as $happened) {
    $rule = SegmentRule::fromArray(['conditions' => [
        ['type' => 'activity', 'event' => 'cart_add', 'happened' => $happened, 'within_days' => 365],
    ]]);
    $ids[] = $review->create('Yük deneyi '.($happened ? 'A' : 'B'), $rule, $draft)->id;
}

$base = 'http://localhost:8000/api/campaigns';
$headers = ['Origin' => 'http://localhost:8000', 'Sec-Fetch-Site' => 'same-origin'];
$versions = array_map(fn (int $id) => Http::acceptJson()->get("{$base}/{$id}")->throw()->json('data.audience.version'), $ids);
$answers = Http::pool(fn (Pool $pool) => array_map(
    fn (int $id, string $version) => $pool->acceptJson()->withHeaders($headers)->post("{$base}/{$id}/approval", ['revision' => 1, 'audience_version' => $version]),
    $ids,
    $versions,
));
foreach ($answers as $answer) {
    if (! $answer instanceof Illuminate\Http\Client\Response || $answer->status() !== 200) {
        fwrite(STDERR, 'Approval failed: '.($answer instanceof Illuminate\Http\Client\Response ? $answer->body() : (string) $answer)."\n");
        exit(1);
    }
}
echo implode(' ', $ids), "\n";
PHP
)
read -r A B <<<"$IDS"
APPROVED_AT=$(date +%s.%N)
echo "campaigns $A and $B approved; messages: $(sql "select string_agg(channel || ' ' || n, ', ') from (select channel, count(*) n from messages group by channel order by channel) c")"

# Withdraw SMS consent of the last recipients (their messages are sent last) right after the approval.
read -r WITHDRAWN_IDS WITHDRAWN_AT <<<"$(sql "with last as (select distinct recipient_id from messages where channel = 'sms' order by recipient_id desc limit $WITHDRAWN),
    changed as (update recipients set sms_consent = false, updated_at = now() where id in (select recipient_id from last) returning id)
    select string_agg(id::text, ',') || ' ' || to_char(clock_timestamp() at time zone 'utc', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') from changed")"
echo "SMS consent withdrawn for $WITHDRAWN recipients at $WITHDRAWN_AT"

wait_until() { # <fraction of messages final>
    local target=$1
    while :; do
        IFS=/ read -r done total <<<"$(finished)"
        if [ $((done * 100)) -ge $((total * target)) ]; then echo "  $done/$total final"; return; fi
        sleep 1
    done
}

step "3. Chaos while sending"
wait_until 20
echo "SIGKILL to two workers, started again 2 s later (their reserved jobs come back after retry_after, 30 s)"
docker kill -s KILL "${PROJECT}-queue-1" "${PROJECT}-queue-2" >/dev/null
sleep 2
docker start "${PROJECT}-queue-1" "${PROJECT}-queue-2" >/dev/null
at_kill=$(finished)
wait_until 50
echo "restarting the app and every worker (docker compose restart app queue), at $(finished)"
"${E2E[@]}" restart app queue >/dev/null 2>&1
echo "  after the restart: $(finished) final (at the SIGKILL: $at_kill)"
"${E2E[@]}" up -d --wait app >/dev/null 2>&1
echo "  dashboard endpoint once the app is back: campaign $A $(report "$A"), campaign $B $(report "$B")"

step "4. Waiting until every message is final"
deadline=$((SECONDS + 900))
while :; do
    IFS=/ read -r done total <<<"$(finished)"
    [ "$done" = "$total" ] && break
    [ $SECONDS -ge $deadline ] && { echo "Timed out: $done/$total final" >&2; exit 1; }
    sleep 2
done
echo "dashboard endpoint: campaign $A $(report "$A"), campaign $B $(report "$B")"
echo "all $total messages final $(awk -v a="$APPROVED_AT" -v b="$(date +%s.%N)" 'BEGIN { printf "%.1f", b - a }') s after the approval"

step "5. Checks"
php_in_app -e WITHDRAWN_IDS="$WITHDRAWN_IDS" -e WITHDRAWN_AT="$WITHDRAWN_AT" -e GRACE="$GRACE" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$provider = 'http://mock-provider:8090';
$accepted = collect(Http::get("{$provider}/v1/messages", ['limit' => 1000000])->throw()->json('data'))->keyBy('idempotency_key');
$stats = Http::get("{$provider}/_stats")->throw()->json();
$messages = DB::table('messages')->get()->keyBy('idempotency_key');
$withdrawnAt = new DateTimeImmutable(getenv('WITHDRAWN_AT'));
$withdrawn = array_map('intval', explode(',', (string) getenv('WITHDRAWN_IDS')));
$settled = $withdrawnAt->modify('+'.(int) getenv('GRACE').' seconds');

$failures = [];
$check = function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL')."  {$label}".($detail === '' ? '' : " ({$detail})")."\n";
    if (! $ok) {
        $failures[] = $label;
    }
};

$byStatus = $messages->groupBy(fn ($m) => "{$m->channel}/{$m->status}")->map->count()->sortKeys();
echo 'statuses: '.$byStatus->map(fn ($n, $k) => "{$k} {$n}")->implode(', ')."\n";
echo 'attempts: '.$messages->groupBy('attempts')->map->count()->sortKeys()->map(fn ($n, $k) => "{$k}×{$n}")->implode(', ')."\n";

$check('every message is final', $messages->whereIn('status', ['queued', 'sending', 'retrying'])->isEmpty());
$perTarget = $accepted->groupBy(fn ($a) => ($a['metadata']['campaign_id'] ?? '?')."|{$a['channel']}|{$a['to']}")->filter(fn ($g) => $g->count() > 1);
$check('no campaign reached the same address on the same channel twice', $perTarget->isEmpty(), "{$accepted->count()} accepted");
$check('the provider accepted nothing the database does not know', $accepted->keys()->diff($messages->keys())->isEmpty());
$sentMissing = $messages->where('status', 'sent')->keys()->diff($accepted->keys());
$check('every "sent" message was accepted by the provider', $sentMissing->isEmpty(), "{$messages->where('status', 'sent')->count()} sent");
$notSent = $messages->whereIn('status', ['failed', 'skipped'])->keys()->intersect($accepted->keys());
$check('no "failed" or "skipped" message was accepted', $notSent->isEmpty(), "{$messages->whereIn('status', ['failed', 'skipped'])->count()} failed or skipped");
// Enough to diagnose a failed check before the stack is removed.
foreach ([...$sentMissing->all(), ...$notSent->all()] as $key) {
    $m = $messages[$key];
    echo "      {$m->id} {$m->channel} {$m->status} attempts={$m->attempts} unknown=".json_encode($m->outcome_unknown)
        ." error=".json_encode($m->last_error).' provider='.json_encode($accepted[$key] ?? null)."\n";
}
$sameText = $messages->where('status', 'sent')->every(fn ($m) => $accepted[$m->idempotency_key]['body'] === $m->body && $accepted[$m->idempotency_key]['to'] === $m->address);
$check('accepted text and address equal the approved message', $sameText);
$unknown = $messages->where('status', 'unknown');
echo '      unknown outcome: '.$unknown->count().', of which the provider in fact accepted '.$unknown->keys()->intersect($accepted->keys())->count()."\n";

$affected = $messages->where('channel', 'sms')->whereIn('recipient_id', $withdrawn);
$acceptedAt = fn ($m) => isset($accepted[$m->idempotency_key]) ? new DateTimeImmutable($accepted[$m->idempotency_key]['accepted_at']) : null;
$late = $affected->filter(fn ($m) => $acceptedAt($m) !== null && $acceptedAt($m) > $settled);
$inFlight = $affected->filter(fn ($m) => $acceptedAt($m) !== null && $acceptedAt($m) > $withdrawnAt && $acceptedAt($m) <= $settled)->count();
$skipped = $affected->where('skip_reason', 'consent_withdrawn')->count();
$check('no SMS accepted after its consent was withdrawn (beyond calls already under way)', $late->isEmpty(),
    count($withdrawn)." withdrawn: {$skipped} skipped, ".$affected->filter(fn ($m) => $acceptedAt($m) !== null && $acceptedAt($m) <= $withdrawnAt)->count()
    ." accepted before, {$inFlight} within ".getenv('GRACE')." s (under way), {$late->count()} later");

foreach (['sms', 'email'] as $channel) {
    $s = $stats[$channel];
    $check("{$channel}: at most 100 calls within any one second at the provider", $s['max_calls_in_one_second'] <= 100,
        "most {$s['max_calls_in_one_second']} from {$s['max_window_start']}, {$s['calls']} calls, ".json_encode($s['answers']).", {$s['first_call']} → {$s['last_call']}");
}
$check("the provider's own limit never refused a call", $stats['over_limit'] === 0, "over_limit {$stats['over_limit']}");

exit($failures === [] ? 0 : 1);
PHP
