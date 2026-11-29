package reader.store;

import org.junit.jupiter.api.AfterAll;
import org.junit.jupiter.api.BeforeAll;
import org.junit.jupiter.api.Test;
import org.testcontainers.junit.jupiter.Testcontainers;
import org.testcontainers.mysql.MySQLContainer;
import reader.api.BodyStore.CachedBody;
import reader.config.DbEnv;

import java.sql.Connection;
import java.sql.Statement;
import java.util.Map;
import java.util.Optional;
import java.util.OptionalLong;

import static org.assertj.core.api.Assertions.assertThat;

@Testcontainers
class BodyRepoIT {

    static final MySQLContainer MYSQL = new MySQLContainer("mysql:8.4");
    static final long PK = 5_000_000_000L;       // > 2^32
    static final long NUMBER = 4_294_967_301L;   // > 2^32
    static Database db;
    static BodyRepo repo;

    @BeforeAll
    static void start() throws Exception {
        MYSQL.start();
        db = Database.start(DbEnv.from(Map.of(
                "DB_HOST", MYSQL.getHost(),
                "DB_PORT", String.valueOf(MYSQL.getMappedPort(3306)),
                "DB_NAME", MYSQL.getDatabaseName(),
                "DB_USER", MYSQL.getUsername(),
                "DB_PASSWORD", MYSQL.getPassword())));
        repo = new BodyRepo(db.dataSource());
        try (Connection c = db.dataSource().getConnection(); Statement s = c.createStatement()) {
            s.executeUpdate("INSERT INTO newsgroups (id, name) VALUES (1, 'mock.big'), (2, 'mock.empty')");
            s.executeUpdate("INSERT INTO messages (id, message_id, threaded) VALUES"
                    + " (" + PK + ", '<cached@mock.invalid>', TRUE),"
                    + " (" + (PK + 1) + ", '<uncached@mock.invalid>', TRUE)");
            s.executeUpdate("INSERT INTO messages (id, message_id, is_phantom, threaded)"
                    + " VALUES (" + (PK + 2) + ", '<phantom@mock.invalid>', TRUE, TRUE)");
            s.executeUpdate("INSERT INTO group_articles VALUES (1, " + NUMBER + ", " + PK + "),"
                    + " (1, " + (NUMBER + 1) + ", " + (PK + 1) + ")");
            s.executeUpdate("INSERT INTO message_bodies VALUES (" + PK + ", 'Subject: café\\r\\n',"
                    + " 'Body ☃\\n', '2026-11-29 15:00:00.123')");
        }
    }

    @AfterAll
    static void stop() {
        if (db != null) {
            db.close();
        }
        MYSQL.stop();
    }

    @Test
    void groupExists() {
        assertThat(repo.groupExists("mock.big")).isTrue();
        assertThat(repo.groupExists("MOCK.BIG")).isFalse(); // utf8mb4_bin: names are case-sensitive
        assertThat(repo.groupExists("no.such")).isFalse();
    }

    @Test
    void resolvesArticleNumbersAbove2To32() {
        assertThat(repo.messagePkByArticle("mock.big", NUMBER)).isEqualTo(OptionalLong.of(PK));
        assertThat(repo.messagePkByArticle("mock.big", NUMBER & 0xFFFF_FFFFL)).isEmpty(); // no truncation
        assertThat(repo.messagePkByArticle("mock.empty", NUMBER)).isEmpty();
    }

    @Test
    void resolvesMessageIdsButNotPhantoms() {
        assertThat(repo.messagePkByMessageId("<cached@mock.invalid>")).isEqualTo(OptionalLong.of(PK));
        assertThat(repo.messagePkByMessageId("<CACHED@mock.invalid>")).isEmpty(); // ascii_bin
        assertThat(repo.messagePkByMessageId("<phantom@mock.invalid>")).isEmpty();
    }

    @Test
    void readsCachedBodyInUtc() {
        Optional<CachedBody> b = repo.body(PK);
        assertThat(b).contains(new CachedBody("<cached@mock.invalid>", "Subject: café\r\n", "Body ☃\n",
                "2026-11-29T15:00:00.123Z"));
        assertThat(repo.body(PK + 1)).isEmpty();
    }
}
