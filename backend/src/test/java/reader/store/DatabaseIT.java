package reader.store;

import org.junit.jupiter.api.AfterAll;
import org.junit.jupiter.api.BeforeAll;
import org.junit.jupiter.api.Test;
import org.testcontainers.junit.jupiter.Testcontainers;
import org.testcontainers.mysql.MySQLContainer;
import reader.config.DbEnv;

import java.sql.Connection;
import java.sql.ResultSet;
import java.util.ArrayList;
import java.util.List;
import java.util.Map;

import static org.assertj.core.api.Assertions.assertThat;

@Testcontainers
class DatabaseIT {

    static final MySQLContainer MYSQL = new MySQLContainer("mysql:8.4");
    static Database db;

    @BeforeAll
    static void start() {
        MYSQL.start();
        db = Database.start(DbEnv.from(Map.of(
                "DB_HOST", MYSQL.getHost(),
                "DB_PORT", String.valueOf(MYSQL.getMappedPort(3306)),
                "DB_NAME", MYSQL.getDatabaseName(),
                "DB_USER", MYSQL.getUsername(),
                "DB_PASSWORD", MYSQL.getPassword())));
    }

    @AfterAll
    static void stop() {
        if (db != null) {
            db.close();
        }
        MYSQL.stop();
    }

    @Test
    void migratesTheSchema() throws Exception {
        List<String> tables = new ArrayList<>();
        try (Connection c = db.dataSource().getConnection();
             ResultSet rs = c.getMetaData().getTables(MYSQL.getDatabaseName(), null, "%", new String[]{"TABLE"})) {
            while (rs.next()) {
                tables.add(rs.getString("TABLE_NAME").toLowerCase());
            }
        }
        assertThat(tables).contains("flyway_schema_history");
        assertThat(tables.size()).isGreaterThan(1);
    }

    @Test
    void isHealthyWhileTheDbIsUp() {
        assertThat(db.isHealthy()).isTrue();
    }

    @Test
    void migratingTwiceIsANoOp() {
        Database.migrate(DbEnv.from(Map.of(
                "DB_HOST", MYSQL.getHost(),
                "DB_PORT", String.valueOf(MYSQL.getMappedPort(3306)),
                "DB_NAME", MYSQL.getDatabaseName(),
                "DB_USER", MYSQL.getUsername(),
                "DB_PASSWORD", MYSQL.getPassword())));
        assertThat(db.isHealthy()).isTrue();
    }
}
