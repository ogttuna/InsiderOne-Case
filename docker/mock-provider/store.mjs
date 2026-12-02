// Durable storage of the mock provider (DECISIONS.md §17): accepted messages and a log of every call.
//
// A message is accepted at most once per idempotency key. Node runs this code on one thread and every method
// below is synchronous, so "look up the key, insert if new" cannot interleave with another request. The write is
// committed (WAL, synchronous=FULL) before the caller answers, so an accepted message survives a crash or restart.
import { randomUUID } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';

export function openStore(file) {
    const db = new DatabaseSync(file);
    db.exec(`
        PRAGMA journal_mode = WAL;
        PRAGMA synchronous = FULL;
        CREATE TABLE IF NOT EXISTS messages (
            idempotency_key TEXT PRIMARY KEY,
            id TEXT NOT NULL UNIQUE,
            channel TEXT NOT NULL,
            recipient TEXT NOT NULL,
            subject TEXT,
            body TEXT NOT NULL,
            campaign_id TEXT,
            metadata TEXT NOT NULL,
            accepted_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS messages_campaign ON messages (campaign_id, channel);
        CREATE TABLE IF NOT EXISTS calls (
            id INTEGER PRIMARY KEY,
            channel TEXT NOT NULL,
            kind TEXT NOT NULL,
            received_at_ms REAL NOT NULL,
            status INTEGER
        );
        CREATE INDEX IF NOT EXISTS calls_channel ON calls (channel, received_at_ms);
    `);

    const findStatement = db.prepare('SELECT * FROM messages WHERE idempotency_key = ? AND channel = ?');
    const insertStatement = db.prepare(`
        INSERT INTO messages (idempotency_key, id, channel, recipient, subject, body, campaign_id, metadata, accepted_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    `);
    const callStatement = db.prepare('INSERT INTO calls (channel, kind, received_at_ms) VALUES (?, ?, ?)');
    const callStatusStatement = db.prepare('UPDATE calls SET status = ? WHERE id = ?');

    const view = (row) =>
        row === undefined
            ? null
            : {
                  id: row.id,
                  idempotency_key: row.idempotency_key,
                  channel: row.channel,
                  to: row.recipient,
                  subject: row.subject,
                  body: row.body,
                  metadata: JSON.parse(row.metadata),
                  accepted_at: row.accepted_at,
              };

    return {
        /**
         * Accepts a message once per key. A repeated key returns the first record (`duplicate: true`); a repeated
         * key with different content is refused (`conflict: true`), as real providers do.
         */
        accept({ key, channel, to, subject = null, body, metadata = {} }, now = new Date()) {
            const existing = view(findStatement.get(key, channel));
            if (existing !== null) {
                const same = existing.to === to && existing.body === body && (existing.subject ?? null) === subject;
                return { record: existing, duplicate: true, conflict: !same };
            }
            insertStatement.run(
                key,
                `msg_${randomUUID()}`,
                channel,
                to,
                subject,
                body,
                metadata.campaign_id === undefined ? null : String(metadata.campaign_id),
                JSON.stringify(metadata),
                now.toISOString(),
            );
            return { record: view(findStatement.get(key, channel)), duplicate: false, conflict: false };
        },

        find(key, channel) {
            return view(findStatement.get(key, channel));
        },

        list({ campaignId = null, channel = null, limit = 1000 } = {}) {
            const where = [];
            const params = [];
            if (campaignId !== null) {
                where.push('campaign_id = ?');
                params.push(String(campaignId));
            }
            if (channel !== null) {
                where.push('channel = ?');
                params.push(channel);
            }
            const sql = `SELECT * FROM messages ${where.length ? `WHERE ${where.join(' AND ')}` : ''}
                ORDER BY accepted_at, id LIMIT ?`;
            return db
                .prepare(sql)
                .all(...params, limit)
                .map(view);
        },

        /** Logs a call as it arrives; returns its id so its answer can be logged too. */
        logCall(channel, kind, receivedAtMs) {
            return Number(callStatement.run(channel, kind, receivedAtMs).lastInsertRowid);
        },

        logStatus(callId, status) {
            callStatusStatement.run(status, callId);
        },

        /**
         * Per channel: calls received (sends and status lookups), accepted messages, and the most calls that arrived
         * within any one-second window (the limit in R-10).
         */
        stats({ campaignId = null } = {}) {
            const result = {};
            for (const channel of ['sms', 'email']) {
                const times = db
                    .prepare('SELECT received_at_ms AS t FROM calls WHERE channel = ? ORDER BY received_at_ms')
                    .all(channel)
                    .map((row) => row.t);
                let peak = 0;
                let peakAt = null;
                for (let start = 0, end = 0; end < times.length; end++) {
                    while (times[end] - times[start] >= 1000) start++;
                    if (end - start + 1 > peak) {
                        peak = end - start + 1;
                        peakAt = new Date(times[start]).toISOString();
                    }
                }
                const byStatus = Object.fromEntries(
                    db
                        .prepare('SELECT coalesce(status, 0) AS s, count(*) AS n FROM calls WHERE channel = ? GROUP BY 1')
                        .all(channel)
                        .map((row) => [row.s === 0 ? 'no_answer' : String(row.s), row.n]),
                );
                const accepted = campaignId === null
                    ? db.prepare('SELECT count(*) AS n FROM messages WHERE channel = ?').get(channel).n
                    : db
                          .prepare('SELECT count(*) AS n FROM messages WHERE channel = ? AND campaign_id = ?')
                          .get(channel, String(campaignId)).n;
                result[channel] = {
                    calls: times.length,
                    answers: byStatus,
                    accepted,
                    max_calls_in_one_second: peak,
                    max_window_start: peakAt,
                    first_call: times.length ? new Date(times[0]).toISOString() : null,
                    last_call: times.length ? new Date(times.at(-1)).toISOString() : null,
                };
            }
            return result;
        },

        close() {
            db.close();
        },
    };
}
