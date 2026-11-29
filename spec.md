# NNTP Reader — Specification

Status: **Draft v0.3** (2026-11-29). All open questions answered; see [Decisions](#13-decisions).

## 1. Goals

A self-hosted, multithreaded Usenet reader for **text newsgroups**. It is read-only for now.

| # | Goal |
|---|------|
| G1 | **64-bit safe throughout.** Article numbers, counts and high-water marks go well past 2³¹−1 (2,147,483,647). Every layer, from the NNTP parser through Java and MySQL to PHP, must store and compare them as 64-bit values. Overflowing Int32 is what broke the previous reader, so this is the top requirement. |
| G2 | **Multithreaded fetching.** Use several NNTP connections in parallel, up to the provider's connection limit. Splitting work across groups and across ranges inside one group. |
| G3 | **Resumable and incremental.** A restart or crash never refetches what is already stored. Later syncs fetch only articles newer than the last stored one. |
| G4 | **Web UI** in PHP for browsing groups, threads and articles. |
| G5 | **Runs in Docker**, with configuration from a file mapped in from the host. |
| G6 | **Ready for binaries later.** Nothing in the design should stop binary groups (multipart and yEnc posts, NZB generation) being added without a rewrite. |

### Non-goals (for now)

- Posting, cancelling or superseding articles.
- Downloading or decoding binaries.
- Multiple users or authentication in the web UI. It is a single user on the home network only, and the UI is never exposed to the internet.
- Full-text search of article bodies. This may come later; see §12.

## 2. Architecture

```
            host
 ┌──────────────────────────────────────────────────────────────┐
 │  ./config/config.yml  (read-only bind mount)                 │
 │                                                              │
 │  docker compose                                              │
 │  ┌────────────┐   HTTP (JSON)    ┌──────────────────────┐    │
 │  │  frontend  │ ───────────────► │       backend        │    │
 │  │ PHP 8.3 +  │  body fetch,     │   Java 21 service    │──────► NNTP provider
 │  │ nginx/fpm  │  sync control,   │  sync engine + API   │    │   (TLS, N conns)
 │  └─────┬──────┘  status          └──────────┬───────────┘    │
 │        │ SQL (read-mostly)                  │ SQL (writes)   │
 │        ▼                                    ▼                │
 │  ┌────────────────────────────────────────────────────┐      │
 │  │                  MySQL 8.4                         │      │
 │  │      named volume for data persistence             │      │
 │  └────────────────────────────────────────────────────┘      │
 └──────────────────────────────────────────────────────────────┘
```

Three containers managed by `docker compose`, which the user starts with one `docker compose up`:

| Service | Responsibility |
|---|---|
| `db` | MySQL 8.4. Data lives on a named volume. The port is not exposed to the host by default. |
| `backend` | Java 21. Owns every NNTP connection. Runs the sync engine and serves a small internal HTTP API. It is the only writer of article data. |
| `frontend` | PHP 8.3 (php-fpm + nginx). Reads listings directly from MySQL for speed. Calls the backend API for anything that needs NNTP, such as fetching a body or starting a sync. |

**Why PHP doesn't talk NNTP itself:** all connection limits, pooling, retries and 64-bit handling stay in one place. The frontend is never blocked by, or competing with, the sync engine for connections.

## 3. Repository layout

```
/
├── spec.md
├── docker-compose.yml
├── config/
│   ├── config.example.yml     # committed
│   └── config.yml             # git-ignored, the real one
├── backend/
│   ├── Dockerfile             # multi-stage: maven build → eclipse-temurin:21-jre
│   ├── pom.xml
│   └── src/
│       ├── main/java/…        # see §5
│       ├── main/resources/db/migration/   # Flyway SQL migrations
│       └── test/java/…
└── frontend/
    ├── Dockerfile
    ├── nginx.conf
    ├── composer.json
    ├── public/index.php       # front controller
    ├── src/                   # controllers, repositories, view helpers
    ├── templates/
    └── tests/
```

The existing `src/` tree is replaced. Its ideas carry over (a task queue, config-driven groups, workers), but none of the code does. See §11.

## 4. Configuration

There is one YAML file, bind-mounted read-only into the backend at `/config/config.yml`. The frontend only needs DB credentials and the backend URL, which it gets as environment variables from `docker-compose.yml`. Those variables come from the same `.env` that compose reads.

```yaml
# config/config.example.yml
nntp:
  host: news.eternal-september.org
  port: 119
  tls: false                 # plain NNTP; see §13 decision 5
  username: changeme
  password: changeme
  maxConnections: 4          # eternal-september's limit; never exceed it
  connectTimeoutSeconds: 15
  readTimeoutSeconds: 60

database:
  host: db
  port: 3306
  name: nntp_reader
  username: nntp
  password: changeme

sync:
  intervalMinutes: 15        # periodic incremental sync; 0 = manual only
  chunkSize: 5000            # articles per OVER request
  maxAttemptsPerChunk: 5

groups:                      # subscribed groups; wildmats allowed
  - comp.lang.java.programmer
  - uk.*

api:
  port: 8080
```

- The backend checks the file's modification time and reloads `groups` and `sync` without a restart. Changes to `nntp` and `database` need a restart, and the backend logs a message saying so.
- Secrets never go into the image or into git. `.gitignore` covers `config/config.yml` and `.env`.

## 5. Backend (Java)

### 5.1 Stack

| Concern | Choice |
|---|---|
| Language | Java 21 (LTS), Maven |
| NNTP | Apache Commons Net 3.11 (`NNTPClient`), using only its `long`-returning APIs (`getFirstArticleLong`, `getLastArticleLong`, `getArticleCountLong`, `selectArticle(long, …)`, …). It is wrapped behind our own interface so it can be replaced if it ever falls short. |
| DB access | JDBC + HikariCP connection pool. Plain SQL, no ORM. |
| Migrations | Flyway, run at startup |
| Config | SnakeYAML 2.x (or Jackson YAML) mapped onto Java `record`s |
| HTTP API | JDK `HttpServer` or Javalin. Small and lightweight. |
| Logging | SLF4J + Logback |
| Tests | JUnit 5, AssertJ, Testcontainers (MySQL), an in-process fake NNTP server |

### 5.2 Packages

```
reader
├── App                      # wiring and lifecycle
├── config                   # records + file watcher
├── nntp
│   ├── NntpConnection       # interface: group(), over(range), article(id), body(id), list…
│   ├── CommonsNetConnection # implementation
│   ├── ConnectionPool       # bounded pool of authenticated connections, size = maxConnections
│   └── OverviewParser       # OVER/XOVER line → OverviewRecord (tolerant of malformed lines)
├── sync
│   ├── SyncScheduler        # periodic + on-demand triggers
│   ├── GroupPlanner         # decides which ranges a group needs
│   ├── RangeFetcher         # fetches one range, parses, persists
│   └── SyncProgress         # live counters for the status API
├── store                    # repositories: GroupRepo, ArticleRepo, RangeRepo, BodyRepo
├── threading                # References → thread_root resolution
└── api                      # HTTP handlers
```

### 5.3 The threading model (concurrency)

The main constraint is that **an NNTP connection is a stateful, single-conversation socket**. The current group and current article are per-connection state. Rules:

1. **One connection is used by one thread at a time.** Connections are borrowed from `ConnectionPool` and returned afterwards. They are never shared. (This fixes the old design, where every worker shared one `NNTPClient`.)
2. The pool size is `nntp.maxConnections`. Work runs on a **virtual-thread executor**, and the pool's semaphore is what limits concurrency. Blocking socket I/O is cheap on virtual threads.
3. The **unit of work is a range**: `(group, low, high)`, at most `chunkSize` articles. Ranges from different groups, and ranges within one big group, all run in parallel.
4. Each range task:
   1. borrows a connection,
   2. sends `GROUP` if the connection's current group is different,
   3. sends `OVER low-high` (falling back to `XOVER`),
   4. streams and parses lines,
   5. writes them in batches (for example 500 rows per batch, using `INSERT … ON DUPLICATE KEY UPDATE`) inside one transaction that also marks the range `done`,
   6. returns the connection.
4. **Completion tracking** uses `CompletableFuture`s per group sync, not "the queue looks empty". That avoids the old race where workers quit while more work was still being queued.
5. **Failures:** a range that fails, for example from a timeout or dropped connection, is marked `failed`. Its attempt count goes up, and it is retried with exponential backoff, up to `maxAttemptsPerChunk`. A broken connection is thrown away and the pool opens a replacement. Other ranges carry on.
6. **Shutdown:** on SIGTERM the backend stops planning new work, lets in-flight ranges finish (with a timeout), sends `QUIT` on every connection, and exits. Any unfinished range is still `pending` or `in_progress` in the DB, and becomes `pending` again at the next start.
8. **On-demand body fetches** from the UI have priority over sync work. One connection is reserved for them (configurable) so the UI stays responsive during a large initial sync. With the provider's limit of 4, that leaves 3 connections for header sync.

### 5.4 Sync algorithm (per group)

```
GROUP g  →  (count, low, high)            # all long
stored_high = groups.high_water           # highest article we have fully synced
if first sync:
    start = low                           # fetch headers for every article the server holds
else:
    start = max(low, stored_high + 1)
split [start, high] into non-overlapping ranges of chunkSize:
    [start, start+chunk-1], [start+chunk, start+2·chunk-1], …, […, high]
insert ranges into sync_ranges (pending) — idempotent
dispatch all pending/failed ranges for g
when all ranges up to some point are done:
    advance groups.high_water to the highest contiguous done article
update groups.low_water = low  (server has expired older articles)
```

- The ranges are **inclusive and non-overlapping**. This fixes the old off-by-one, where chunk boundaries were fetched twice.
- `high_water` only moves forward over ranges that are *contiguously* complete, so a gap left by a failed range is never skipped.
- Server renumbering, where the server's `high` is lower than our `stored_high`, is detected and logged. The group is then marked as needing a full resync and nothing is overwritten.
- Headers (overview data) for **every** article are fetched. Bodies are never downloaded during sync, only on demand (§5.8). A first sync of a large group can take a while, but `sync_ranges` makes it resumable and the UI can browse what has arrived so far.

### 5.5 64-bit rules (G1)

- In Java, article numbers and counts are always `long`, and `int` is never used for them. A small value type, `record ArticleNumber(long value)`, is optional; it makes mistakes show up at compile time.
- The overview parser uses `Long.parseUnsignedLong`/`Long.parseLong`, and a value that is not a number marks the line as malformed rather than throwing.
- In MySQL they are `BIGINT UNSIGNED`.
- Over the HTTP API, article numbers are sent as **JSON strings**, so no client, whether JavaScript or anything else, loses precision above 2⁵³.
- Tests include fixtures with numbers just below and above 2³¹, 2³² and 2⁵³.

### 5.6 Header handling

- RFC 2047 encoded-words (`=?UTF-8?B?…?=`) in Subject and From are decoded at ingest. The raw value is kept as well.
- Dates are parsed leniently, because Usenet dates vary wildly, and stored as UTC. If a date can't be parsed, the value is NULL and the raw string is kept.
- Everything is stored as `utf8mb4`. Bodies in unknown charsets are decoded using the `Content-Type` charset, falling back to windows-1252 if that fails.

### 5.7 Threading (conversation trees)

At ingest, each message's `References` header (falling back to `In-Reply-To`) is used to work out `thread_root_id`:

- If the earliest referenced Message-ID is already stored, its root is used.
- Otherwise, the earliest referenced ID becomes a "phantom" root. When that message arrives later, the phantom is replaced and its descendants are attached to it.
- Messages with no references are their own root.

This is a simplified version of jwz's threading algorithm. Grouping by subject alone, for broken newsreaders that drop References, is deferred.

### 5.8 Internal HTTP API

It is only reachable on the compose network.

| Method & path | Purpose |
|---|---|
| `GET  /health` | Liveness, plus DB and NNTP reachability |
| `GET  /status` | Per-group sync state: ranges pending/done/failed, articles per second, active connections |
| `POST /sync` | Sync all subscribed groups now |
| `POST /groups/{name}/sync` | Sync one group |
| `GET  /groups/{name}/articles/{number}/body` | Return the body: from the cache if present, otherwise fetched from NNTP and cached |
| `GET  /messages/{messageId}/body` | Same, looked up by Message-ID |
| `POST /groups/refresh-list` | Run `LIST ACTIVE` and `LIST NEWSGROUPS` to refresh the catalogue of available groups |

## 6. Database schema (initial)

Cross-posting means one message can appear in several groups, each time with a different article number. So **messages** and **group memberships** are stored in separate tables.

```sql
CREATE TABLE newsgroups (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(255) NOT NULL UNIQUE,
  description     VARCHAR(1024) NULL,
  posting_status  CHAR(1) NULL,                 -- y / n / m
  subscribed      BOOLEAN NOT NULL DEFAULT FALSE,
  server_low      BIGINT UNSIGNED NULL,
  server_high     BIGINT UNSIGNED NULL,
  server_count    BIGINT UNSIGNED NULL,
  high_water      BIGINT UNSIGNED NULL,          -- highest contiguous article we have
  needs_resync    BOOLEAN NOT NULL DEFAULT FALSE,
  last_synced_at  DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE messages (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id      VARCHAR(250) NOT NULL,         -- <…@…>, ASCII
  subject         VARCHAR(1024) NULL,            -- decoded
  subject_raw     VARCHAR(1024) NULL,
  from_name       VARCHAR(255) NULL,
  from_email      VARCHAR(255) NULL,
  from_raw        VARCHAR(512) NULL,
  posted_at       DATETIME NULL,                 -- UTC
  date_raw        VARCHAR(128) NULL,
  bytes           BIGINT UNSIGNED NULL,
  line_count      INT UNSIGNED NULL,
  references_raw  TEXT NULL,
  parent_msg_id   VARCHAR(250) NULL,
  thread_root_id  BIGINT UNSIGNED NULL,          -- FK messages.id (may point to a phantom)
  is_phantom      BOOLEAN NOT NULL DEFAULT FALSE,
  UNIQUE KEY uq_message_id (message_id) ,
  KEY ix_thread (thread_root_id),
  KEY ix_parent (parent_msg_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sync_ranges (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id        INT UNSIGNED NOT NULL,
  range_low       BIGINT UNSIGNED NOT NULL,
  range_high      BIGINT UNSIGNED NOT NULL,
  status          ENUM('pending','in_progress','done','failed') NOT NULL,
  attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  articles_found  INT UNSIGNED NULL,             -- ≤ chunkSize, int is fine
  last_error      VARCHAR(1024) NULL,
  updated_at      DATETIME(3) NOT NULL,
  UNIQUE KEY uq_range (group_id, range_low, range_high),
  KEY ix_status (status, group_id),
  FOREIGN KEY (group_id) REFERENCES newsgroups(id)
) ENGINE=InnoDB;

CREATE TABLE read_state (                        -- single-user for now
  message_pk      BIGINT UNSIGNED PRIMARY KEY,
  read_at         DATETIME(3) NOT NULL,
  starred         BOOLEAN NOT NULL DEFAULT FALSE,
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB;
```

**Binaries later (G6):** binary groups will add `binary_files` and `binary_parts` tables keyed to `messages`. Overview ingest can then send subjects matching the `(n/m)` pattern to a part assembler. Nothing above needs to change for that.

## 7. Frontend (PHP)

### 7.1 Stack

- PHP 8.3 (php-fpm) behind nginx, in one container (or two, if preferred).
- A deliberately light stack: PDO for MySQL, Guzzle or curl for the backend API, Twig for templates, and a tiny router. A full framework isn't needed at this size. **Decided:** PDO, Twig and basic routing; no framework.
- Pages are rendered on the server. Small amounts of JavaScript (htmx or plain JS) are used for the status panel and for loading article bodies without a full page reload.

### 7.2 64-bit in PHP

- The image is 64-bit, so `PHP_INT_SIZE === 8`. This is asserted at startup and the app refuses to run otherwise.
- PDO with `ATTR_EMULATE_PREPARES=false` returns native ints. Article numbers are still treated as opaque strings in URLs and templates, and as ints only in SQL parameters. Values ≥ 2⁶³ can't occur in practice, but `BIGINT UNSIGNED` would allow them, so the code never does arithmetic on article numbers in PHP.

### 7.3 Pages

| Page | Content |
|---|---|
| **Groups** | Subscribed groups with unread and total counts and the last sync time. Buttons to subscribe or unsubscribe and to sync now. |
| **Catalogue** | Every group on the server (from `LIST`), searchable, with a subscribe action. |
| **Group view** | Threads, newest activity first and paginated with keyset pagination (not OFFSET, which is too slow at millions of rows). Shows subject, author, reply count and latest date. A toggle switches to a flat list. |
| **Thread view** | An indented tree of messages. Selecting one shows the body, which is fetched through the backend if it isn't cached yet. Opening a message marks it read. |
| **Status** | A live view of `/status`: active connections, ranges in flight, throughput and failures with their errors. |

Bodies are shown as escaped plain text, with quote levels (`>`) styled and URLs linked. HTML bodies are never rendered.

## 8. Docker

```yaml
# docker-compose.yml (sketch)
services:
  db:
    image: mysql:8.4
    environment:
      MYSQL_DATABASE: nntp_reader
      MYSQL_USER: nntp
      MYSQL_PASSWORD: ${DB_PASSWORD}
      MYSQL_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes: [dbdata:/var/lib/mysql]
    healthcheck: { test: ["CMD", "mysqladmin", "ping", "-h", "localhost"], interval: 5s }

  backend:
    build: ./backend
    depends_on: { db: { condition: service_healthy } }
    volumes: ["./config/config.yml:/config/config.yml:ro"]
    restart: unless-stopped

  frontend:
    build: ./frontend
    depends_on: [backend, db]
    environment:
      DB_HOST: db
      DB_NAME: nntp_reader
      DB_USER: nntp
      DB_PASSWORD: ${DB_PASSWORD}
      BACKEND_URL: http://backend:8080
    ports: ["8000:80"]
    restart: unless-stopped

volumes:
  dbdata:
```

Only the frontend's port is published. MySQL and the backend API stay internal.

**Decided:** three containers under docker compose, with only `frontend` facing the outside world. `db` and `backend` publish no ports and are reachable only on the compose network.

## 9. Testing strategy

| Layer | Approach |
|---|---|
| Overview parser, header decoding, range splitting, threading | Pure unit tests, including the 2³¹/2³²/2⁵³ boundary fixtures |
| NNTP client wrapper and sync engine | An in-process **fake NNTP server** (a small socket server answering `AUTHINFO`, `GROUP`, `OVER`, `BODY`, `LIST`) that can be scripted to return huge article numbers, malformed lines, slow responses and dropped connections |
| Repositories | Testcontainers MySQL, running the real Flyway migrations |
| Concurrency | A fake server with N simulated connections. Asserts no range is lost or duplicated, the connection limit is never exceeded, and a restart in the middle of a sync resumes correctly |
| Frontend | PHPUnit for repositories and helpers against a test DB, plus a smoke test of each page in compose |

## 10. Delivery phases

Each phase ends with something that runs.

1. **Skeleton.** Compose file, the three containers, Flyway migrations, config loading, `/health`. The PHP page shows "backend OK, DB OK".
2. **Group catalogue.** `LIST ACTIVE`/`NEWSGROUPS` into `newsgroups`. The PHP catalogue and subscribe pages.
3. **Single-connection sync.** Planner, range table, OVER ingest and header decoding, all 64-bit end to end. The PHP group view lists articles flat.
4. **Multithreaded sync.** Connection pool, virtual-thread executor, retries, graceful shutdown, `/status` and the status page.
5. **Bodies and threading.** On-demand body fetch with caching, References threading, the thread view, read state.
6. **Polish.** Periodic scheduler, config hot-reload, keyset pagination tuning, unread counts.
7. **Later.** Binaries (parts, yEnc, NZB), full-text search, multiple users, posting.

## 11. Disposition of existing code

| Existing | Fate |
|---|---|
| `NNTPReader`, `ManageQueue`, `Worker`, `task/*` | Replaced by `App`, `sync/*` and `nntp/ConnectionPool` |
| `MysqlConnection`, `ReaderDatabase`, `*Row` | Replaced by HikariCP + `store/*` |
| `config/*` | Replaced by records plus a watcher. The mtime-reload idea is kept. |
| `src/main/resources/config.yml` | **Deleted.** The credentials in it belong to a provider that no longer exists, so they are defunct and no history rewrite is needed. |
| `pom.xml` | Moves to `backend/pom.xml` with current dependency versions and Java 21 |

## 12. Future considerations

- **Full-text search:** MySQL `FULLTEXT` on subject first, bodies later, or an external engine if that proves too slow.
- **Expiry and retention:** a local retention policy (for example, keep N days per group) so the DB doesn't grow without limit.
- **Kill-files and scoring:** filters on author and subject.
- **Multiple NNTP servers:** a primary plus fill servers. This matters most for binaries.

## 13. Decisions

| # | Question | Decision |
|---|---|---|
| 1 | Container layout | Three containers under docker compose. Only `frontend` publishes a port. |
| 2 | PHP stack | Minimal: PDO, Twig and basic routing. No framework. |
| 3 | Initial sync | Fetch headers for **all** articles the server holds. No newest-N limit. |
| 4 | Bodies | Downloaded only on demand when an article is opened, then cached. No prefetch. |
| 5 | Provider | eternal-september.org, at most **4 connections**. Connects on **port 119** with plain NNTP. Note that `AUTHINFO` then sends the username and password unencrypted. The `tls` option stays in the config, so implicit TLS (563) or STARTTLS can be switched on later. Before phase 2, check the server's `CAPABILITIES` response for auth requirements and `OVER` support. The `XOVER` fallback stays either way. |
| 6 | Access | Home network only. No authentication in the UI. |
| 7 | Repository | Restructure this repo in place on a branch. The old committed credentials are defunct, so there is no history purge. |
