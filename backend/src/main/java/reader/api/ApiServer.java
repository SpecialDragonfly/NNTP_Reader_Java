package reader.api;

import io.javalin.Javalin;
import io.javalin.http.Context;
import io.javalin.http.HttpStatus;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;

import java.util.LinkedHashMap;
import java.util.Map;

/** The backend's HTTP API (technical-spec §5). Phase 1 only serves {@code /health}. */
public final class ApiServer implements AutoCloseable {

    private static final Logger log = LoggerFactory.getLogger(ApiServer.class);

    static final String NNTP_NOT_CHECKED = "not checked";

    private final Javalin app;

    private ApiServer(Javalin app) {
        this.app = app;
    }

    public static ApiServer start(int port, Health health) {
        ApiServer server = new ApiServer(create(health));
        server.app.start(port);
        log.info("HTTP API listening on port {}", server.port());
        return server;
    }

    static Javalin create(Health health) {
        Javalin app = Javalin.create(cfg -> {
            cfg.showJavalinBanner = false;
            cfg.useVirtualThreads = true;
        });
        app.get("/health", ctx -> health(ctx, health));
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
