# Provider notes: news.eternal-september.org

These findings come from `make probe`, also runnable as `java -jar nntp-reader.jar probe`. The run was on 2026-11-29, anonymous over plain NNTP on port 119. Run the probe again when the provider changes or something looks odd. These notes describe what the server actually said. They are not what RFC 3977 says it should say.

## Connection

- The greeting was `200 nntp.eternal-september.org InterNetNews NNRP server INN 2.8.0 (20261127 snapshot) ready (posting ok)`.
- Connecting took about 370 ms from home, so the per-connection setup cost is not trivial.
- Anonymous access works. The greeting is `200`, so posting is allowed even without auth. We never post.
- The server is already in reader mode, so no `MODE READER` is needed.
- `QUIT` replies `205 Bye!`.

## CAPABILITIES

```
VERSION 2
IMPLEMENTATION INN 2.8.0
AUTHINFO USER
COMPRESS DEFLATE
HDR
LIST ACTIVE ACTIVE.TIMES COUNTS DISTRIB.PATS DISTRIBUTIONS HEADERS MODERATORS MOTD NEWSGROUPS OVERVIEW.FMT SUBSCRIPTIONS
OVER
POST
READER
STARTTLS
XPAT
```

- `OVER` is supported, so we never need the `XOVER` fallback here. We keep the fallback for other servers.
- `HDR` is available if we ever need a single header across a range.
- `LIST COUNTS` exists. It gives exact per-group counts and may be cheaper than `GROUP` for each group.
- `STARTTLS` is offered on port 119. Implicit TLS on 563 is the usual alternative. Credentials must never be sent before TLS.
- `COMPRESS DEFLATE` is offered. It could cut bandwidth for large `OVER` ranges, but it is not needed for v1.
- `AUTHINFO USER` is listed even before login. No SASL mechanisms are advertised.

## OVERVIEW.FMT

```
Subject:
From:
Date:
Message-ID:
References:
:bytes
:lines
Xref:full
```

- This is the standard order. Fields 1 to 7 come after the article number.
- `Xref:full` means the Xref field **includes its header name**, for example `Xref: nntp.eternal-september.org eternal-september.config:1321`. The overview parser has to strip the `Xref: ` prefix. Fields without `full` carry no name.
- The parser should read `LIST OVERVIEW.FMT` once per connection rather than hard-coding the order. If that is not possible, it should at least check the order at startup.

## LIST ACTIVE eternal-september.*

| group | high | low | flag |
|---|---|---|---|
| eternal-september.config | 1321 | 1115 | y |
| eternal-september.grouprequests | 951 | 775 | y |
| eternal-september.info | 350 | 217 | y |
| eternal-september.moderated | 195 | 89 | m |
| eternal-september.newusers | 3915 | 2456 | y |
| eternal-september.nocems | 398 | 392 | y |
| eternal-september.support | 21144 | 10511 | y |
| eternal-september.talk | 9675 | 3354 | y |
| eternal-september.test | 20450 | 6788 | y |
| eternal-september.spam | 58 | 22 | y |

- High and low numbers are **zero-padded to 10 digits** on the wire, for example `0000001321`. They need parsing as `long`, not as strings.
- The flags seen were `y` (posting allowed) and `m` (moderated).
- Low water marks are well above 1, so old articles expire. Older articles disappear from the server over time, and we must not treat missing numbers below `low` as errors.

## GROUP and OVER

- `GROUP eternal-september.config` replied `211 202 1115 1321`.
  - The estimated count of 202 is **less than** high − low + 1, which is 207. Article numbers are sparse.
  - Progress and "unread" counts must not be computed as `high - low + 1`. They should use the count, or better, what we have actually stored.
- `OVER 1317-1321` replied `224` with 5 tab-separated lines.
  - The first article had an empty References field, as a thread root does. An empty field is normal.
  - Date formats vary even within 5 articles: `+0800`, `+0000` and `-0000 (UTC)`.
    - The date parser must accept a trailing comment in parentheses and `-0000`.
    - It should fall back to storing NULL and logging, never fail the batch.
- `DATE` replied `111 20261129151228`, which is the server's UTC clock as `yyyyMMddHHmmss`. This is useful for clock-skew checks or a future `NEWNEWS`/`NEWGROUPS`.

## Implications for later phases

1. The **overview parser** maps fields by name from `LIST OVERVIEW.FMT`, strips the `Xref: ` prefix and tolerates empty fields.
2. **Date parsing** has to be lenient: RFC 5322 dates with optional comments and `-0000`. If parsing fails, store NULL rather than throw.
3. **Article numbers** are `long`, parsed from zero-padded strings. We must expect gaps and never assume they are contiguous.
4. **Sync** fetches ranges with `OVER` in batches from our stored high-water mark up to the server's `high`. A gap between our mark and the server's `low` means articles have expired, which is not an error.
5. **Connection cost** is about 370 ms to connect, so reuse connections across groups within a sync pass.
6. **TLS** works either through `STARTTLS` on 119 or implicit TLS on 563. Keep the `tls` config option, and refuse to send credentials over plain text.
