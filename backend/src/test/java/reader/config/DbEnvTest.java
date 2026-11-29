package reader.config;

import org.junit.jupiter.api.Test;

import java.util.Map;

import static org.assertj.core.api.Assertions.assertThat;
import static org.assertj.core.api.Assertions.catchThrowableOfType;

class DbEnvTest {

    @Test
    void readsAllVariables() {
        DbEnv e = DbEnv.from(Map.of("DB_HOST", "db", "DB_PORT", "3306", "DB_NAME", "nntp",
                "DB_USER", "reader", "DB_PASSWORD", "pw"));
        assertThat(e.jdbcUrl()).startsWith("jdbc:mysql://db:3306/nntp?");
        assertThat(e.jdbcUrl()).contains("connectionTimeZone=UTC");
        assertThat(e.toString()).doesNotContain("pw,").doesNotContain("=pw");
    }

    @Test
    void namesEveryMissingVariable() {
        ConfigException ex = catchThrowableOfType(ConfigException.class,
                () -> DbEnv.from(Map.of("DB_HOST", "db", "DB_USER", " ")));
        assertThat(ex.getMessage())
                .contains("DB_PORT").contains("DB_NAME").contains("DB_USER").contains("DB_PASSWORD")
                .doesNotContain("DB_HOST");
    }

    @Test
    void rejectsBadPort() {
        ConfigException ex = catchThrowableOfType(ConfigException.class,
                () -> DbEnv.from(Map.of("DB_HOST", "db", "DB_PORT", "abc", "DB_NAME", "n",
                        "DB_USER", "u", "DB_PASSWORD", "p")));
        assertThat(ex.getMessage()).contains("DB_PORT");
    }
}
