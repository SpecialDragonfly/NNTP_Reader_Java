package reader.store;

import com.zaxxer.hikari.HikariConfig;
import com.zaxxer.hikari.HikariDataSource;
import org.flywaydb.core.Flyway;
import org.flywaydb.core.api.output.MigrateResult;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import reader.config.DbEnv;

import javax.sql.DataSource;
import java.sql.Connection;
import java.sql.SQLException;

/** Runs Flyway at startup, then owns the HikariCP pool (technical-spec §3, §6). */
public final class Database implements AutoCloseable {

    private static final Logger log = LoggerFactory.getLogger(Database.class);

    /** How long a health check may wait for a connection before reporting the DB as down. */
    private static final long CHECK_CONNECTION_TIMEOUT_MS = 2_000;
    private static final int CHECK_VALID_TIMEOUT_SECONDS = 2;

    private final HikariDataSource pool;

    private Database(HikariDataSource pool) {
        this.pool = pool;
    }

    /** Migrates the schema, then opens the pool. Throws if the DB can't be reached or migrated. */
    public static Database start(DbEnv env) {
        migrate(env);
        HikariConfig hc = new HikariConfig();
        hc.setPoolName("db");
        hc.setJdbcUrl(env.jdbcUrl());
        hc.setUsername(env.user());
        hc.setPassword(env.password());
        hc.setMaximumPoolSize(10);
        hc.setConnectionTimeout(CHECK_CONNECTION_TIMEOUT_MS);
        hc.setValidationTimeout(1_000);
        Database db = new Database(new HikariDataSource(hc));
        log.info("Connection pool open to {}:{}/{}", env.host(), env.port(), env.name());
        return db;
    }

    static void migrate(DbEnv env) {
        Flyway flyway = Flyway.configure()
                .dataSource(env.jdbcUrl(), env.user(), env.password())
                .locations("classpath:db/migration")
                .connectRetries(10)
                .load();
        MigrateResult result = flyway.migrate();
        log.info("Flyway: schema at version {} ({} migration(s) applied)",
                result.targetSchemaVersion != null ? result.targetSchemaVersion : flyway.info().current().getVersion(),
                result.migrationsExecuted);
    }

    public DataSource dataSource() {
        return pool;
    }

    /** True if a connection can be borrowed and answers within a couple of seconds. Never throws. */
    public boolean isHealthy() {
        try (Connection c = pool.getConnection()) {
            return c.isValid(CHECK_VALID_TIMEOUT_SECONDS);
        } catch (SQLException | RuntimeException e) {
            log.debug("DB health check failed: {}", e.toString());
            return false;
        }
    }

    @Override
    public void close() {
        pool.close();
        log.info("Connection pool closed");
    }
}
