# NNTP Reader: Technical Specification

Status: **v1.0** (2026-11-29)
Product spec: [`spec.md`](spec.md) (Draft v0.3). That document covers goals and scope. This one is the build reference: if they disagree, this document wins for implementation detail.

Changes from `spec.md` are listed in [§1](#1-decisions-added-by-this-document) and called out where they apply.

---

## 1. Decisions added by this document

| # | Topic | Decision |
|---|---|---|
| T1 | Subscriptions | The **DB is the source of truth** (`newsgroups.subscribed`). Config `groups` patterns *seed* subscriptions: each matching group is subscribed **once**, the first time it matches. After that, the UI can subscribe and unsubscribe freely, and a restart or reload never re-subscribes a group the user turned off. Removing a pattern from config does not unsubscribe anything. |
| T2 | Ranges that keep failing | After `maxAttemptsPerChunk` failures a range becomes `dead`. `high_water` treats a dead range as settled and **moves past it**. Dead ranges show on the status page with their last error and can be retried by hand. Articles in a dead range are missing until that retry succeeds. |
| T3 | DB credentials | They come **only from the environment** (`.env` → compose). The `database` block is removed from `config.yml`. Backend and frontend read the same `DB_*` variables. |
| T4 | Threading | Ingest never resolves threads. A **single-threaded Threader** resolves `thread_root_id` for newly stored messages after their batch commits. This removes races between parallel range workers. Threads can appear a few seconds after their messages. |
| T5 | Message-ID collation | `message_id` and `parent_msg_id` are `ascii` / `ascii_bin`. Message-IDs are case-sensitive, so the default `ai_ci` collation would merge distinct IDs. |
| T6 | Groups dropped from config | Covered by T1: they are not unsubscribed, and no data is deleted. |
| T7 | Full resync | A manual action (API and UI) for a group flagged `needs_resync`. It deletes that group's `group_articles` and `sync_ranges`, resets `high_water`, and re-plans from the server's `low`. Rows in `messages`, `message_bodies` and `read_state` are kept, because they are keyed by Message-ID. |
| T8 | Reserved body connections | New config key `nntp.reservedForBodies` (default `1`). It must be less than `maxConnections`. |
| T9 | Who writes what | The **backend** writes `newsgroups`, `messages`, `group_articles`, `message_bodies`, `sync_ranges` and `thread_groups`. The **frontend** writes only `read_state`. The frontend changes subscriptions through the backend API so that the backend can start a sync. |
| T10 | HTTP framework | **Javalin 6**. |
| T11 | Frontend container | **One container** runs nginx and php-fpm. |
| T12 | CI | GitHub Actions, from phase 1. It runs backend `mvn verify` (with Testcontainers) and frontend PHPUnit. |
| T13 | Thread listing | A new `thread_groups` table, maintained by the Threader, holds per-group thread aggregates. It makes keyset pagination of the group view cheap (§6, §7.2). |

---

## 2. Architecture

The topology is unchanged from `spec.md` §2: there are three compose services, `db`, `backend` and `frontend`, and only `frontend` publishes a port.

```
browser ──HTTP:8000──► frontend (nginx + php-fpm)
                          │  SQL: reads everything, writes read_state
                          │  HTTP JSON: bodies, sync, subscribe, status
                          ▼
                       backend (Java 21) ──NNTP:119 ×≤4──► news.eternal-september.org
                          │  SQL: the only writer of article data
                          ▼
                       db (MySQL 8.4, volume dbdata)
```

---

## 3. Repository layout

```
/
├── spec.md                    # product spec
├── technical-spec.md          # this document
├── docker-compose.yml
├── Makefile                   # demo commands: up, fake, probe, mock-data, mock-clear
├── .env.example               # committed; .env is git-ignored
├── .github/workflows/ci.yml
├── config/
│   ├── config.example.yml     # committed
│   └── config.yml             # git-ignored
├── dev/
│   └── mock-data/             # deterministic mock.* generator (phase 2)
├── docs/provider-notes.md     # phase 1 probe findings
├── fake-nntp/                 # fake NNTP server + scenarios (phase 4)
├── backend/
│   ├── Dockerfile
│   ├── pom.xml
│   └── src/{main,test}/…
└── frontend/
    ├── Dockerfile
    ├── docker/nginx.conf
    ├── docker/entrypoint.sh
    ├── composer.json
    ├── public/index.php
    ├── src/
    ├── templates/
    └── tests/
```

The old root `src/`, root `pom.xml` and `src/main/resources/config.yml` are deleted in phase 1 (see `spec.md` §11).

---

## 4. Configuration

### 4.1 `.env` (compose, git-ignored)

```dotenv
DB_NAME=nntp_reader
DB_USER=nntp
DB_PASSWORD=changeme
DB_ROOT_PASSWORD=changeme-root
```

Compose passes `DB_HOST=db`, `DB_PORT=3306`, `DB_NAME`, `DB_USER` and `DB_PASSWORD` to both `backend` and `frontend`. If any of them is missing, the backend exits at startup with a non-zero code and logs which ones.

### 4.2 `config/config.yml` (backend only, mounted read-only at `/config/config.yml`)

```yaml
nntp:
  host: news.eternal-september.org
  port: 119
  tls: false                  # false | implicit | starttls  (only false is implemented in v1)
  username: null              # optional; null/absent = anonymous (no AUTHINFO)
  password: null
  maxConnections: 4           # hard ceiling, never exceeded
  reservedForBodies: 1        # T8; must be < maxConnections
  connectTimeoutSeconds: 15
  readTimeoutSeconds: 60

sync:
  intervalMinutes: 15         # 0 = manual only
  chunkSize: 5000             # articles per range / OVER request, 100..100000
  maxAttemptsPerChunk: 5
  backoffBaseSeconds: 5       # retry delay = min(base * 2^(attempts-1), 600) ± 20% jitter
  insertBatchSize: 500

groups:                       # seed patterns (T1); RFC 3977 wildmat
  - eternal-september.*       # readable anonymously; the default for development and demos

api:
  port: 8080
```

The config is mapped onto immutable records (`NntpConfig`, `SyncConfig`, `ApiConfig`, `AppConfig`) and validated at load. Validation errors list every failing field.

### 4.3 Hot reload

`ConfigWatcher` polls the file's mtime every 10 s. When it changes:

- `sync` and `groups` are applied straight away. New patterns run through subscription seeding (§5.6).
- If `nntp` or `api` changed, the backend logs a WARN that the change needs a restart and keeps using the old values.
- If the new file doesn't parse or validate, the backend logs an ERROR and keeps the last good config.

---

## 5. Backend

### 5.1 Stack and dependencies

| Concern | Choice |
|---|---|
| Runtime | Java 21 (eclipse-temurin:21-jre), Maven 3.9 |
| NNTP | `commons-net:commons-net:3.11.x`, behind `NntpConnection` |
| DB | `com.mysql:mysql-connector-j`, HikariCP, plain JDBC |
| Migrations | Flyway (`flyway-mysql`), run at startup before anything else |
| Config | Jackson `jackson-dataformat-yaml` → records |
| HTTP | Javalin 6 with Jackson |
| Logging | SLF4J + Logback, one-line text format to stdout |
| Tests | JUnit 5, AssertJ, Testcontainers MySQL, in-process fake NNTP server |

### 5.2 Packages

```
reader
├── App                       # wiring, startup order, shutdown hook
├── config/                   # records, ConfigLoader, ConfigWatcher, Wildmat
├── nntp/
│   ├── NntpConnection        # interface (below)
│   ├── CommonsNetConnection
│   ├── ConnectionPool        # two-lane pool (§5.3)
│   ├── OverviewParser
│   └── NntpException         # carries response code; isConnectionBroken()
├── sync/
│   ├── SyncScheduler         # periodic + on-demand triggers, per-group dedupe
│   ├── GroupPlanner          # GROUP → ranges (§5.4)
│   ├── RangeDispatcher       # round-robin across groups onto the sync lane
│   ├── RangeFetcher          # one range: OVER → parse → persist
│   ├── HighWaterAdvancer
│   └── SyncProgress          # in-memory counters for /status
├── ingest/
│   ├── HeaderDecoder         # RFC 2047, From splitting
│   ├── DateParser            # lenient → UTC
│   └── BodyDecoder           # CTE + charset (§5.8)
├── threading/
│   └── Threader              # single-threaded (§5.7)
├── store/                    # GroupRepo, MessageRepo, RangeRepo, BodyRepo, ThreadGroupRepo
├── catalogue/
│   └── CatalogueService      # LIST ACTIVE / NEWSGROUPS, subscription seeding
└── api/                      # Javalin routes + DTOs
```

```java
public interface NntpConnection extends AutoCloseable {
    GroupInfo group(String name);                       // record GroupInfo(String name, long count, long low, long high)
    Stream<OverviewRecord> over(long low, long high);   // falls back to XOVER; empty on 423
    RawArticle article(String messageId);               // headers + body; throws NotFoundException on 430
    Stream<ActiveEntry> listActive(String wildmat);
    Stream<GroupDescription> listNewsgroups(String wildmat);
    Set<String> capabilities();
    Optional<String> currentGroup();
    boolean isHealthy();
    void close();                                       // sends QUIT, then closes the socket
}
```

`over()` returns a lazily read stream, and the caller must close it. All article numbers are `long`.

### 5.3 Connection pool

- There are two lanes. The **sync lane** has `maxConnections − reservedForBodies` permits. The **body lane** has `reservedForBodies` permits.
- A body request takes a body-lane permit. If none is free, it may take a free sync-lane permit without waiting for it. Otherwise it waits on the body lane. Sync work only ever uses the sync lane. The total number of open sockets is therefore never more than `maxConnections`, and the concurrency tests assert this.
- Connections open lazily and are cached per lane. If `username` is set, they authenticate with `AUTHINFO USER/PASS`; otherwise they stay anonymous. eternal-september serves `eternal-september.*` to anonymous clients. If an anonymous connection gets `480` (authentication required), the backend logs an ERROR naming the group and marks that group's sync as failed. It doesn't retry until credentials are configured. Idle connections close after 5 minutes, because servers drop idle sessions.
- A borrower that gets an `NntpException` where `isConnectionBroken()` is true (IO error, timeout, `400`/`502`/`503`) gives the connection back as **broken**. The pool closes it without sending QUIT, and the next borrower gets a fresh one.
- The pool tracks each connection's current group, so `RangeFetcher` only sends `GROUP` when the group differs.
- If authentication fails (`481`/`482`), the backend logs an ERROR and pauses sync for 15 minutes. It doesn't keep hammering the server.

### 5.4 Sync

**Trigger.** A sync of group *g* starts from the periodic schedule, `POST /sync`, `POST /groups/{name}/sync`, or a new subscription. If *g* is already syncing, the trigger is ignored and the API returns `202` with `"alreadyRunning": true`.

**Planning** (on a sync-lane connection):

```
info = GROUP g                                  # count, low, high : long
update newsgroups set server_low/high/count = info, last_synced_at = now

if info.count == 0 or info.high < info.low:     # empty group
    done
if high_water != null and info.high < high_water:
    needs_resync = true; log WARN; done         # renumbered; see T7
start = (high_water == null) ? info.low : max(info.low, high_water + 1)
if start > info.high: done                      # nothing new

for lo in start .. info.high step chunkSize:
    hi = min(lo + chunkSize - 1, info.high)
    INSERT IGNORE sync_ranges(group_id, lo, hi, 'pending')
```

Ranges are inclusive and never overlap. Planning always starts at `high_water + 1`. Ranges above `high_water` that already exist were planned by an earlier sync and have the same boundaries, because `start` only changes once `high_water` moves. When `high_water` moves (or `chunkSize` changes) while ranges above it are still pending, the new ranges can start part-way through an old one. The planner prevents overlap by starting new planning at `max(start, MAX(range_high)+1)` over the group's existing ranges.

When `info.low` is above `high_water + 1`, the server has expired articles in between. Planning starts at `info.low`, and the gap is never fetched.

**Range states:**

```
pending ──claim──► in_progress ──ok──► done
   ▲                    │
   │                  error
   │                    ▼
   └──(next_attempt_at)── failed ──attempts ≥ max──► dead
                                                       │
   pending ◄───────── manual retry (attempts = 0) ─────┘
```

- **Claim**: `UPDATE … SET status='in_progress' WHERE id=? AND status IN ('pending','failed')`. If no rows change, another worker has it.
- At startup, every `in_progress` row is reset to `pending`.
- `failed` ranges only become eligible again once `next_attempt_at ≤ now`.

**Dispatch.** `RangeDispatcher` takes eligible ranges round-robin across the groups that are syncing, so one huge group can't starve the small ones. Each range runs on a virtual thread after it gets a sync-lane permit.

**RangeFetcher**, for one range:

1. Borrow a sync connection. Send `GROUP g` if needed.
2. Send `OVER lo-hi`. If the server answers `500`/`501`, use `XOVER` instead (the choice is cached per server). A `423` response means the range is empty.
3. Parse each line with `OverviewParser`. Malformed lines are counted and logged at DEBUG, with the first 200 characters.
4. Buffer `insertBatchSize` records, then write them (§5.5). The last batch goes in the same transaction as `status='done', articles_found=n`. Earlier batches commit separately; this is safe because every write is idempotent.
5. Return the connection.
6. On error, set `status = (attempts+1 ≥ max) ? 'dead' : 'failed'`, increment `attempts`, and record `last_error` and `next_attempt_at`.

**High-water advance.** This runs after every range finishes, under a lock per group:

```
hw = high_water
for r in ranges where range_low > coalesce(hw, -1) order by range_low:
    if r.status not in ('done','dead'): break
    hw = r.range_high
update newsgroups set high_water = hw
```

Gaps between ranges only come from server expiry at planning time, and those articles are gone, so a gap never stops the walk. `dead` counts as settled (T2).

**Completion.** Each group sync returns a `CompletableFuture<GroupSyncResult>`. It completes when the group has no `pending`, `in_progress` or eligible `failed` ranges left. Failed ranges waiting on backoff keep it open.

### 5.5 Ingest (writing overview records)

For each batch, inside one transaction:

1. **Upsert messages:**
   ```sql
   INSERT INTO messages (message_id, subject, subject_raw, from_name, from_email, from_raw,
                         posted_at, date_raw, bytes, line_count, references_raw, parent_msg_id,
                         is_phantom, threaded)
   VALUES (…, FALSE, FALSE), …
   ON DUPLICATE KEY UPDATE
     subject        = IF(is_phantom, VALUES(subject), subject),
     …                                        -- same pattern for every header column
     threaded       = IF(is_phantom, FALSE, threaded),
     is_phantom     = FALSE;                  -- must be last: earlier IF()s read the old value
   ```
   A message that already exists (because it was cross-posted) is left unchanged. A phantom is filled in and queued for the Threader again.
2. Resolve `message_pk` for the batch: `SELECT id, message_id FROM messages WHERE message_id IN (…)`.
3. `INSERT IGNORE INTO group_articles (group_id, article_number, message_pk) VALUES …`.

`parent_msg_id` is the **last** Message-ID in `References`. If `References` is empty, it is `In-Reply-To`. `references_raw` stores the header after folding is removed.

A record without a Message-ID, or with one longer than 250 bytes, is malformed and skipped.

### 5.6 Catalogue and subscriptions

- `POST /groups/refresh-list` runs `LIST ACTIVE` and then `LIST NEWSGROUPS`, and upserts `name`, `posting_status`, `server_low/high` and `description`. It runs automatically at startup if `newsgroups` is empty, and once a day after that.
- **Seeding (T1).** After every catalogue refresh and every config (re)load, run:
  ```sql
  UPDATE newsgroups SET subscribed = TRUE, seeded_at = NOW(3)
  WHERE seeded_at IS NULL AND <name matches any config pattern>
  ```
  Wildmats are matched in Java (`config.Wildmat`, RFC 3977 §4: `*`, `?`, `[…]`, `!` negation, `,` lists) against names loaded from the DB. Because `seeded_at` is set exactly once, an unsubscribe is never undone, while groups that appear in the catalogue later still get seeded.
- A config pattern that matches a name not yet in the catalogue is created as a row (`subscribed=TRUE, seeded_at=NOW`) only if it has no wildcards. That lets an exact group name work before the first `LIST`.
- Subscribing through the API sets `subscribed=TRUE` and triggers a sync. Unsubscribing sets it to `FALSE`, stops planning new ranges for the group and lets ranges in flight finish. Data is kept.

### 5.7 Threader (T4)

There is one `Threader` thread. It wakes when ingest commits (signalled in memory) and every 5 s, then works through the backlog:

```
loop:
  batch = SELECT id, message_id, references_raw, parent_msg_id FROM messages
          WHERE threaded = FALSE AND is_phantom = FALSE ORDER BY id LIMIT 1000
  for m in batch:
      refs = parse(m.references_raw)  or  [m.parent_msg_id]  or  []
      root = refs.empty ? m.id : resolveRoot(refs[0], depth=0)
      old  = m.thread_root_id
      UPDATE messages SET thread_root_id = root, threaded = TRUE WHERE id = m.id
      if root != m.id:
          # m may have been a phantom root before: move its descendants under the real root
          UPDATE messages SET thread_root_id = root WHERE thread_root_id = m.id
      touched += {root, m.id, old}
  recompute thread_groups for every root in touched
  commit
```

`resolveRoot(mid)`:

- If no row exists, `INSERT IGNORE` a phantom (`is_phantom=TRUE, threaded=TRUE`, root = itself) and return its id.
- If the row is a phantom, return its id.
- If the row is real and `threaded`, return its `thread_root_id`.
- If the row is real and not yet threaded, thread it first by recursion, up to depth 32 (after that, use the row's id). Then return its root.

Phantoms never get `group_articles` rows. Frontend queries must join through `group_articles` or filter `is_phantom = FALSE`.

**`thread_groups` recompute**, for a set of roots *R*:

```sql
DELETE FROM thread_groups WHERE thread_root_id IN (R);
INSERT INTO thread_groups (group_id, thread_root_id, message_count, last_posted_at, last_message_pk)
SELECT ga.group_id, m.thread_root_id, COUNT(*), MAX(m.posted_at), MAX(m.id)
FROM messages m JOIN group_articles ga ON ga.message_pk = m.id
WHERE m.thread_root_id IN (R)
GROUP BY ga.group_id, m.thread_root_id;
```

Subject grouping is out of scope (as in `spec.md` §5.7).

### 5.8 Bodies

`GET /groups/{name}/articles/{number}/body` resolves `message_pk` through `group_articles`. `GET /messages/{messageId}/body` resolves it through `messages`. Either way:

1. If `message_bodies` has the row, return it.
2. Otherwise borrow a **body-lane** connection, send `ARTICLE <message-id>` (no `GROUP` needed), and decode:
   - Headers are kept raw in `headers_raw`.
   - `Content-Transfer-Encoding` of `quoted-printable` or `base64` is decoded. `7bit`, `8bit` and unknown values are passed through.
   - The charset comes from `Content-Type`. If it is missing, use UTF-8 when the bytes are valid UTF-8, and windows-1252 otherwise. If the named charset is unknown or fails to decode, use windows-1252.
   - MIME multipart: take the first `text/plain` part. If there isn't one, take the raw body.
3. `INSERT IGNORE` into `message_bodies` and return the result.

The server answering `430` gives a `404` response with `"error": "not_on_server"`. Concurrent requests for the same message share one in-flight fetch, using a `ConcurrentHashMap<Long, CompletableFuture>`.

### 5.9 64-bit rules

`spec.md` §5.5 applies in full. In addition:

- `OverviewParser` parses article numbers and byte counts with `Long.parseLong`. A negative value or one above `Long.MAX_VALUE` makes the line malformed. `BIGINT UNSIGNED` values above 2⁶³−1 are therefore never produced.
- JDBC binds article numbers with `setLong` / `getLong` only. A unit test scans `store/` for `getInt(`/`setInt(` on article columns.
- Every JSON DTO field holding an article number, count or water mark is a `String`, serialised with a Jackson `ToStringSerializer` on `long`.

### 5.10 Lifecycle

Startup order: load config → validate env → Flyway migrate → HikariCP → reset `in_progress` ranges → start the HTTP API → start the Threader → start ConfigWatcher → refresh the catalogue if it is empty → seed subscriptions → start SyncScheduler.

Shutdown (on SIGTERM, via a JVM shutdown hook):

1. Stop the scheduler and dispatcher.
2. Wait up to 25 s for ranges in flight.
3. Stop the Threader after its current batch.
4. QUIT every connection.
5. Close Hikari.

Compose sets `stop_grace_period: 40s`.

### 5.11 HTTP API

The base URL is `http://backend:8080` and the API is reachable only on the compose network. All bodies are JSON and all article numbers are strings. Errors look like `{"error": "<code>", "message": "<human text>"}`.

| Method & path | Success | Notes |
|---|---|---|
| `GET /health` | `200 {"status":"ok","db":"ok","nntp":"ok"}` | Returns `503` with the failing component(s). The NNTP check reuses the pool's last result (≤ 60 s old) and doesn't open a socket per call. |
| `GET /status` | `200` (below) | |
| `POST /sync` | `202 {"groups":["…"]}` | |
| `POST /groups/{name}/sync` | `202 {"alreadyRunning":false}` | `404 unknown_group`, `409 not_subscribed`, `409 needs_resync` |
| `POST /groups/{name}/resync` | `202` | T7. Only allowed when `needs_resync = TRUE`, otherwise `409`. |
| `PUT /groups/{name}/subscription` | `200 {"subscribed":true}` | Body `{"subscribed": bool}` (T9) |
| `POST /groups/{name}/ranges/retry-dead` | `200 {"reset":"3"}` | T2 |
| `GET /groups/{name}/articles/{number}/body` | `200` (below) | `404 unknown_article`, `404 not_on_server`, `504 nntp_timeout` |
| `GET /messages/{messageId}/body` | `200` | `messageId` is URL-encoded, with the angle brackets included |
| `POST /groups/refresh-list` | `202` | Runs asynchronously. Progress appears in `/status`. |

`GET /status`:

```json
{
  "connections": { "max": 4, "syncLane": { "size": 3, "busy": 3 }, "bodyLane": { "size": 1, "busy": 0 } },
  "articlesPerSecond": 812.4,
  "catalogueRefresh": { "running": false, "lastCompletedAt": "2026-11-29T10:00:00Z" },
  "groups": [
    {
      "name": "uk.rec.cycling",
      "syncing": true,
      "serverLow": "2147480000", "serverHigh": "4294970000", "highWater": "3000004999",
      "needsResync": false,
      "ranges": { "pending": 210, "inProgress": 3, "done": 1450, "failed": 1, "dead": 0 },
      "recentErrors": [ { "range": "3000005000-3000009999", "attempts": 2, "error": "Read timed out", "at": "…" } ]
    }
  ]
}
```

Body response:

```json
{ "messageId": "<abc@example>", "headers": "…raw…", "body": "…decoded text…", "fetchedAt": "…", "cached": true }
```

---

## 6. Database schema

This is Flyway migration `V1__init.sql`. Differences from `spec.md` §6 are marked `-- Tn`.

```sql
CREATE TABLE newsgroups (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  description     VARCHAR(1024) NULL,
  posting_status  CHAR(1) NULL,
  subscribed      BOOLEAN NOT NULL DEFAULT FALSE,
  seeded_at       DATETIME(3) NULL,                                  -- T1
  server_low      BIGINT UNSIGNED NULL,
  server_high     BIGINT UNSIGNED NULL,
  server_count    BIGINT UNSIGNED NULL,
  high_water      BIGINT UNSIGNED NULL,
  needs_resync    BOOLEAN NOT NULL DEFAULT FALSE,
  last_synced_at  DATETIME(3) NULL,
  UNIQUE KEY uq_name (name),
  KEY ix_subscribed (subscribed, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE messages (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id      VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,   -- T5
  subject         VARCHAR(1024) NULL,
  subject_raw     VARCHAR(1024) NULL,
  from_name       VARCHAR(255) NULL,
  from_email      VARCHAR(255) NULL,
  from_raw        VARCHAR(512) NULL,
  posted_at       DATETIME NULL,
  date_raw        VARCHAR(128) NULL,
  bytes           BIGINT UNSIGNED NULL,
  line_count      INT UNSIGNED NULL,
  references_raw  TEXT NULL,
  parent_msg_id   VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NULL,       -- T5
  thread_root_id  BIGINT UNSIGNED NULL,
  is_phantom      BOOLEAN NOT NULL DEFAULT FALSE,
  threaded        BOOLEAN NOT NULL DEFAULT FALSE,                    -- T4
  UNIQUE KEY uq_message_id (message_id),
  KEY ix_thread (thread_root_id),
  KEY ix_parent (parent_msg_id),
  KEY ix_unthreaded (threaded, is_phantom, id)                       -- T4
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE group_articles (
  group_id        INT UNSIGNED NOT NULL,
  article_number  BIGINT UNSIGNED NOT NULL,
  message_pk      BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, article_number),
  KEY ix_message (message_pk),
  FOREIGN KEY (group_id)   REFERENCES newsgroups(id),
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB;

CREATE TABLE message_bodies (
  message_pk      BIGINT UNSIGNED PRIMARY KEY,
  headers_raw     MEDIUMTEXT NULL,
  body            MEDIUMTEXT NOT NULL,
  fetched_at      DATETIME(3) NOT NULL,
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE sync_ranges (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id        INT UNSIGNED NOT NULL,
  range_low       BIGINT UNSIGNED NOT NULL,
  range_high      BIGINT UNSIGNED NOT NULL,
  status          ENUM('pending','in_progress','done','failed','dead') NOT NULL,   -- T2
  attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME(3) NULL,                                  -- backoff
  articles_found  INT UNSIGNED NULL,
  last_error      VARCHAR(1024) NULL,
  updated_at      DATETIME(3) NOT NULL,
  UNIQUE KEY uq_range (group_id, range_low, range_high),
  KEY ix_group_low (group_id, range_low),
  KEY ix_status (status, group_id),
  FOREIGN KEY (group_id) REFERENCES newsgroups(id)
) ENGINE=InnoDB;

CREATE TABLE thread_groups (                                         -- T13
  group_id        INT UNSIGNED NOT NULL,
  thread_root_id  BIGINT UNSIGNED NOT NULL,
  message_count   INT UNSIGNED NOT NULL,
  last_posted_at  DATETIME NULL,
  last_message_pk BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, thread_root_id),
  KEY ix_activity (group_id, last_posted_at, thread_root_id),
  FOREIGN KEY (group_id) REFERENCES newsgroups(id)
) ENGINE=InnoDB;

CREATE TABLE read_state (
  message_pk      BIGINT UNSIGNED PRIMARY KEY,
  read_at         DATETIME(3) NOT NULL,
  starred         BOOLEAN NOT NULL DEFAULT FALSE,
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB;
```

Every timestamp is UTC: the JDBC URL sets `connectionTimeZone=UTC` and PDO runs `SET time_zone = '+00:00'`.

---

## 7. Frontend

### 7.1 Stack

PHP 8.3-fpm and nginx in one image (T11). `entrypoint.sh` starts `php-fpm -D` and then `exec nginx -g 'daemon off;'`. Composer dependencies are `twig/twig`, `nikic/fast-route` and `guzzlehttp/guzzle`, plus `phpunit/phpunit` for dev. There is no framework. JavaScript is limited to htmx (vendored) for body loading and status polling.

Bootstrap (`public/index.php`):

- If `PHP_INT_SIZE !== 8`, exit with a 500 error.
- Create PDO with `ERRMODE_EXCEPTION`, `EMULATE_PREPARES=false` and `utf8mb4`.

### 7.2 Routes

| Route | Page / action | Data source |
|---|---|---|
| `GET /` | Groups (subscribed) | DB |
| `GET /catalogue?q=` | Catalogue, searched with `name LIKE` and paginated by keyset on `name` | DB |
| `POST /groups/{name}/subscription` | Subscribe or unsubscribe, then redirect | API `PUT /groups/{name}/subscription` |
| `POST /groups/{name}/sync` | Sync now | API |
| `GET /g/{name}?before=<ts>,<root>` | Group view, threads | DB `thread_groups` |
| `GET /g/{name}/flat?before=<n>` | Group view, flat | DB `group_articles` keyset on `article_number` |
| `GET /t/{rootId}` | Thread view, as a tree built in PHP from `parent_msg_id` | DB |
| `GET /m/{pk}/body` | htmx fragment that also marks the message read | API body + DB write to `read_state` |
| `POST /m/{pk}/star` | Toggle star | DB |
| `GET /status`, `GET /status/fragment` | Status page, polled every 2 s | API `/status` |
| `POST /groups/{name}/resync`, `POST /groups/{name}/retry-dead` | Admin actions on the status page | API |

Thread keyset query:

```sql
SELECT tg.thread_root_id, tg.message_count, tg.last_posted_at, m.subject, m.from_name
FROM thread_groups tg JOIN messages m ON m.id = tg.thread_root_id
WHERE tg.group_id = :g
  AND (tg.last_posted_at, tg.thread_root_id) < (:ts, :root)
ORDER BY tg.last_posted_at DESC, tg.thread_root_id DESC
LIMIT 50;
```

If the root is a phantom, show the subject of the earliest real message in the thread.

### 7.3 Rules

- Article numbers and Message-IDs are opaque strings in PHP. No arithmetic is done on them, and they go into SQL only as bound parameters.
- Bodies are rendered with `htmlspecialchars`. Then lines are classified by quote depth (`>` count, giving the CSS classes `q1`…`q4`) and `https?://` URLs become links with `rel="noopener noreferrer"`. HTML is never rendered.
- Unread counts are deferred to phase 6. The planned approach is `total − COUNT(read_state ⋈ group_articles)` per group, cached for each page view.

---

## 8. Docker

```yaml
services:
  db:
    image: mysql:8.4
    environment:
      MYSQL_DATABASE: ${DB_NAME}
      MYSQL_USER: ${DB_USER}
      MYSQL_PASSWORD: ${DB_PASSWORD}
      MYSQL_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes: [dbdata:/var/lib/mysql]
    healthcheck: { test: ["CMD", "mysqladmin", "ping", "-h", "localhost"], interval: 5s, retries: 20 }

  backend:
    build: ./backend
    depends_on: { db: { condition: service_healthy } }
    environment: &dbenv
      DB_HOST: db
      DB_PORT: "3306"
      DB_NAME: ${DB_NAME}
      DB_USER: ${DB_USER}
      DB_PASSWORD: ${DB_PASSWORD}
    volumes: ["./config/config.yml:/config/config.yml:ro"]
    healthcheck: { test: ["CMD", "wget", "-qO-", "http://localhost:8080/health"], interval: 10s }
    stop_grace_period: 40s
    restart: unless-stopped

  frontend:
    build: ./frontend
    depends_on: { backend: { condition: service_started }, db: { condition: service_healthy } }
    environment:
      <<: *dbenv
      BACKEND_URL: http://backend:8080
    ports: ["8000:80"]
    restart: unless-stopped

  fake-nntp:                     # dev/demo only: docker compose --profile fake up
    build: ./fake-nntp
    profiles: ["fake"]
    volumes: ["./fake-nntp/scenarios:/scenarios:ro"]

volumes:
  dbdata:
```

**Fake NNTP server** (`fake-nntp/`, a small standalone Maven project). The same code runs in-process in backend tests and as the `fake-nntp` compose service. Scenarios are YAML files in `fake-nntp/scenarios/`, each defining groups with a low/high range, a message generator (seeded, so output is deterministic), and fault injection: per-command latency, dropping the connection every *n* commands, failing given ranges *n* times, and a `renumber` trigger. The default scenario serves:
- `fake.huge`: 200,000 articles numbered from 2³² − 100,000 to 2³² + 100,000, so it crosses the 32-bit boundary.
- `fake.flaky`: one range always fails, which demonstrates `dead`.
- `fake.renumber`: drops its high mark when an admin command is sent.

To point the backend at it, set `nntp.host: fake-nntp`. The repo layout (§3) gains `fake-nntp/` and a top-level `Makefile` of demo commands (`make up`, `make fake`, `make mock-data`, `make mock-clear`).

The backend image is a multi-stage build: `maven:3.9-eclipse-temurin-21` builds the code, and the result runs on `eclipse-temurin:21-jre` as a non-root user, with `-XX:MaxRAMPercentage=75`.

---

## 9. Testing

`spec.md` §9 applies. The concrete cases each phase must cover are:

| Area | Must cover |
|---|---|
| OverviewParser | Numbers at 2³¹−1, 2³¹, 2³²−1, 2³², 2⁵³, 2⁵³+1 and 2⁶³−1. A negative number, a non-numeric value, too few fields, an extra `Xref:` field, and tabs inside a subject. |
| GroupPlanner | First sync, an incremental sync, expiry gap (`low > high_water+1`), renumbering, an empty group, a `chunkSize` change mid-sync, and a final range that is shorter than the rest. |
| HighWaterAdvancer | Contiguous done ranges, a failed range in the middle (stop), a dead range in the middle (advance), and ranges finishing out of order. |
| Ingest | A cross-post across two groups gives one `messages` row and two `group_articles` rows. A phantom gets upgraded. Re-ingesting the same range is a no-op. |
| Threader | A child before its parent, a parent before its child, a grandchild arriving before both, a References loop, a chain deeper than 32, and correct `thread_groups` counts after a merge. |
| BodyDecoder | QP, base64, an unknown charset, invalid UTF-8, and multipart text/plain. |
| Pool and concurrency | A fake server records peak concurrent sockets, which must not exceed `maxConnections`. A body request gets served while all sync permits are busy. A dropped connection gets replaced. The backend is killed mid-sync and restarted, after which `group_articles` exactly equals the server's set, with no duplicates or gaps. |
| API | Every number is a JSON string. Error codes match §5.11. |
| Frontend | PHPUnit for repositories (against the compose DB in CI), the quote and URL renderer, and an HTTP smoke test of every route. |

---

## 10. Delivery

These phases replace the order in `spec.md` §10. The UI is built early against mock data, so every later phase adds behaviour to pages you have already seen.

**Gate.** Each phase ends with a **review stop**. It must:
- be committed on its own branch, `phase-N-<slug>` off `redesign`;
- have CI green;
- come with a demo script: the exact commands to run and what you should see.

The next phase does not start until the review is signed off. Feedback from a review is fixed in that phase before moving on.

Live testing uses **anonymous access to eternal-september, `eternal-september.*` groups only**. Two kinds of mock data cover what live data can't show:
- **Mock DB data:** `mock.*` groups, inserted by `make mock-data` and removed by `make mock-clear`. It never touches real groups.
- **The fake NNTP server** (§8): 64-bit article numbers, volume, and faults.

### Phase 1: Skeleton and provider check

**Status: complete** (2026-11-29, branch `phase-1-skeleton`). Probe findings are in `docs/provider-notes.md`.

*Builds*
- Remove the old code. Add the repo skeleton, `.gitignore`, `.env.example`, `config.example.yml` and the `Makefile`.
- Backend: pom, config records with validation, the env check, Flyway `V1__init.sql`, HikariCP, Javalin `/health` and the Dockerfile.
- Frontend: Dockerfile (nginx and fpm), bootstrap with the `PHP_INT_SIZE` check, and a `/` page.
- `docker-compose.yml` and the CI workflow (T12).
- `make probe`: a one-shot backend command that connects anonymously to eternal-september and prints `CAPABILITIES`, `LIST ACTIVE eternal-september.*`, and `GROUP` plus `OVER` for the last 5 articles of one group. Findings are recorded in `docs/provider-notes.md`.

*You'll see*
- `make up`, then http://localhost:8000 shows **Backend OK · DB OK · NNTP: not checked**.
- Stop the DB with `docker compose stop db` and the page shows DB down.
- `make probe` prints real server output.
- `docs/provider-notes.md` exists.

*Mock data:* none.

### Phase 2: Reader UI on mock data

**Status: complete** (2026-11-29, branch `phase-2-reader-ui`). Demo with `make mock-data`; remove it with `make mock-clear`.

*Builds*
- `make mock-data` inserts:
  - 3 `mock.*` groups.
  - `mock.big` with 5,000 messages whose article numbers start at 4,294,960,000, so they cross 2³².
  - Threads up to 6 deep, including a phantom root and a cross-post.
  - Bodies in `message_bodies`, covering quote levels, URLs, a non-ASCII subject (RFC 2047 already decoded) and a very long line.
  - `thread_groups` rows, written directly by the script.
- Frontend pages:
  - Subscribed groups (`/`).
  - Group view, threaded (`/g/{name}`) and flat (`/g/{name}/flat`), both with keyset pagination.
  - Thread view (`/t/{id}`) as a tree.
  - A body pane loaded with htmx.
  - Read and star state, written to `read_state`.
- Backend: `GET /groups/{name}/articles/{n}/body` and `GET /messages/{id}/body`, serving **from the cache only**. A cache miss returns `404 not_cached` until phase 6.

*You'll see*
- Browse the `mock.*` groups.
- Page through 5,000 articles, with numbers above 4,294,967,295 shown correctly.
- Open threads and read bodies with quote colouring and links.
- Mark messages read or starred, and they stay marked after a reload.

*Mock data:* all of it. Live NNTP is not used.

### Phase 3: Live catalogue and subscriptions

*Builds*
- `CommonsNetConnection` (single connection). `CatalogueService` runs `LIST ACTIVE` and `NEWSGROUPS`.
- Wildmat matching and seeding (T1).
- `PUT /groups/{name}/subscription` and `POST /groups/refresh-list`.
- `GET /health` now checks NNTP.
- Catalogue page with search and subscribe/unsubscribe buttons.

*You'll see*
- The real `eternal-september.*` groups with descriptions on `/catalogue`.
- The groups matched by `config.yml` are already subscribed.
- Unsubscribe one, restart the backend, and it stays unsubscribed.
- The health page shows NNTP OK.

*Mock data:* the `mock.*` groups stay visible alongside real ones until you run `make mock-clear`.

### Phase 4: Live sync on one connection, with threading

*Builds*
- `GroupPlanner`, `sync_ranges`, `RangeFetcher` (OVER/XOVER), `OverviewParser`, `HeaderDecoder`, `DateParser` and ingest (§5.5).
- `HighWaterAdvancer`, run sequentially on one connection.
- The Threader and `thread_groups` maintenance (§5.7).
- `POST /groups/{name}/sync` and the "Sync now" button.
- The `fake-nntp` service and scenarios.

*You'll see*
- Press "Sync now" on a real `eternal-september.*` group. Its real articles appear in the flat and threaded views from phase 2.
- Run `make fake`, which points the backend at `fake-nntp`, then sync `fake.huge`. All 200,000 articles land, numbered across the 2³² boundary, with no gaps (a count query is included in the demo script).
- Sync again and it fetches only new articles.

*Mock data:* the fake server, for 64-bit numbers and volume.

### Phase 5: Multithreaded sync and status page

*Builds*
- `ConnectionPool` with two lanes, `RangeDispatcher` (round-robin), virtual threads, and retry with backoff.
- `dead` ranges and `retry-dead`.
- Graceful shutdown and startup recovery.
- `GET /status`, plus a status page polled every 2 s with admin buttons.

*You'll see*
- Sync `fake.huge` from empty with `maxConnections: 4`. The status page shows 3 busy sync connections, articles/s, and ranges counting down. It finishes noticeably faster than in phase 4.
- `fake.flaky` shows retries, then a `dead` range with its error. "Retry dead" sends it back to pending.
- `docker compose restart backend` mid-sync, and the sync resumes with no duplicates or gaps (verification query included).
- A live sync of several `eternal-september.*` groups at once.

*Mock data:* the fake server, for faults and speed.

### Phase 6: Live bodies and read state

*Builds*
- Fetch bodies on demand over the body lane, with `BodyDecoder` (§5.8), single-flight, and `430` handling.
- Unread counts per group.

*You'll see*
- Open a real `eternal-september.*` article: the body arrives in about a second. Open it again and it's instant, served from the cache.
- An article opens even while a big sync holds every sync connection.
- Unread counts drop as you read.
- A message that has expired on the server shows "no longer on server".

*Mock data:* the fake server, for encoded and multipart bodies and for a body request made while the sync lane is saturated.

### Phase 7: Polish

*Builds*
- `SyncScheduler` (periodic).
- `ConfigWatcher` hot reload.
- Detecting the need for a resync, and the resync action (T7).
- The daily catalogue refresh.
- A pagination performance check against `fake.huge`.

*You'll see*
- Set `intervalMinutes: 1` and new articles on `fake-nntp` arrive by themselves.
- Edit `config.yml` (add a pattern, change `chunkSize`) and the change applies without a restart. A bad YAML edit is logged and ignored.
- Trigger `fake.renumber`: the group is flagged on the status page, and "Resync" rebuilds it while read state survives.

### Later (not scheduled)

Binaries, full-text search, multiple users, posting and TLS (`spec.md` §10 phase 7).

---

## 11. Open items

- Whether MySQL `FULLTEXT` on `subject` is enough for search (Later).
- A retention or expiry policy (`spec.md` §12).
- How often to re-check `needs_resync` groups for false positives, for example a provider briefly reporting a stale `high`.
