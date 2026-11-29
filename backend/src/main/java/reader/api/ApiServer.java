package reader.api;

import io.javalin.Javalin;
import io.javalin.http.Context;
import io.javalin.http.HttpStatus;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.util.LinkedHashMap;
import java.util.Map;
import java.util.OptionalLong;

/** The backend's HTTP API (technical-spec §5). Phase 2 serves {@code /health} and cached bodies (§5.8). */
public final class ApiServer implements AutoCloseable {

    private static final Logger log = LoggerFactory.getLogger(ApiServer.class);

    static final String NNTP_NOT_CHECKED = "not checked";

    private final Javalin app;

    private ApiServer(Javalin app) {
        this.app = app;
    }

    public static ApiServer start(int port, Health health, BodyStore bodies) {
        ApiServer server = new ApiServer(create(health, bodies));
        server.app.start(port);
        log.info("HTTP API listening on port {}", server.port());
        return server;
    }

    static Javalin create(Health health) {
        return create(health, BodyStore.EMPTY);
    }

    static Javalin create(Health health, BodyStore bodies) {
        Javalin app = Javalin.create(cfg -> {
            cfg.showJavalinBanner = false;
            cfg.useVirtualThreads = true;
        });
        app.get("/health", ctx -> health(ctx, health));
        app.get("/groups/{name}/articles/{number}/body", ctx -> bodyByArticle(ctx, bodies));
        app.get("/messages/{messageId}/body", ctx -> bodyByMessageId(ctx, bodies));
        app.error(404, ctx -> {
            // Javalin pre-fills a plain-text "Endpoint ... not found"; keep only JSON bodies set by routes.
            String ct = ctx.res().getContentType();
            if (ct == null || !ct.startsWith("application/json")) {
                error(ctx, HttpStatus.NOT_FOUND, "not_found", "No route for " + ctx.method() + " " + ctx.path());
            }
        });
        app.exception(Exception.class, (e, ctx) -> {
            log.error("Unhandled error on {} {}", ctx.method(), ctx.path(), e);
            error(ctx, HttpStatus.INTERNAL_SERVER_ERROR, "internal_error", e.getClass().getSimpleName());
        });
        return app;
    }

    private static void health(Context ctx, Health health) {
        boolean db = health.dbHealthy();
        Map<String, String> body = new LinkedHashMap<>();
        body.put("status", db ? "ok" : "degraded");
        body.put("db", db ? "ok" : "down");
        body.put("nntp", NNTP_NOT_CHECKED);
        ctx.status(db ? HttpStatus.OK : HttpStatus.SERVICE_UNAVAILABLE).json(body);
    }

    private static void bodyByArticle(Context ctx, BodyStore bodies) {
        String group = ctx.pathParam("name");
        if (!bodies.groupExists(group)) {
            error(ctx, HttpStatus.NOT_FOUND, "unknown_group", "No such group: " + group);
            return;
        }
        String raw = ctx.pathParam("number");
        long number = parseArticleNumber(raw);
        OptionalLong pk = number < 0 ? OptionalLong.empty() : bodies.messagePkByArticle(group, number);
        if (pk.isEmpty()) {
            error(ctx, HttpStatus.NOT_FOUND, "unknown_article", "No article " + raw + " in " + group);
            return;
        }
        sendBody(ctx, bodies, pk.getAsLong());
    }

    private static void bodyByMessageId(Context ctx, BodyStore bodies) {
        String messageId = ctx.pathParam("messageId");
        OptionalLong pk = bodies.messagePkByMessageId(messageId);
        if (pk.isEmpty()) {
            error(ctx, HttpStatus.NOT_FOUND, "unknown_article", "No article " + messageId);
            return;
        }
        sendBody(ctx, bodies, pk.getAsLong());
    }

    private static void sendBody(Context ctx, BodyStore bodies, long messagePk) {
        bodies.body(messagePk).ifPresentOrElse(
                b -> ctx.json(BodyDto.fromCache(b)),
                () -> error(ctx, HttpStatus.NOT_FOUND, "not_cached",
                        "Body is not cached; fetching on demand arrives in a later phase"));
    }

    /** Article numbers are unsigned decimals; anything else (including overflow) is -1. */
    static long parseArticleNumber(String raw) {
        if (raw.isEmpty() || raw.length() > 19 || !raw.chars().allMatch(ch -> ch >= '0' && ch <= '9')) {
            return -1;
        }
        try {
            return Long.parseLong(raw);
        } catch (NumberFormatException e) {
            return -1;
        }
    }

    static void error(Context ctx, HttpStatus status, String code, String message) {
        Map<String, String> body = new LinkedHashMap<>();
        body.put("error", code);
        body.put("message", message);
        ctx.status(status).json(body);
    }

    public int port() {
        return app.port();
    }

    @Override
    public void close() {
        app.stop();
    }
}
