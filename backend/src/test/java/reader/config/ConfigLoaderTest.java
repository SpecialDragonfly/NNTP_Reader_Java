package reader.config;

import org.junit.jupiter.api.Test;

import static org.assertj.core.api.Assertions.assertThat;
import static org.assertj.core.api.Assertions.assertThatThrownBy;
import static org.assertj.core.api.Assertions.catchThrowableOfType;

class ConfigLoaderTest {

    static final String VALID = """
            nntp:
              host: news.eternal-september.org
              port: 119
              tls: false
              username: null
              password: null
              maxConnections: 4
              reservedForBodies: 1
              connectTimeoutSeconds: 15
              readTimeoutSeconds: 60
            sync:
              intervalMinutes: 15
              chunkSize: 5000
              maxAttemptsPerChunk: 5
              backoffBaseSeconds: 5
              insertBatchSize: 500
            groups:
              - eternal-september.*
            api:
              port: 8080
            """;

    @Test
    void parsesTheExampleConfig() {
        AppConfig c = ConfigLoader.parse(VALID, "test");
        assertThat(c.nntp().host()).isEqualTo("news.eternal-september.org");
        assertThat(c.nntp().port()).isEqualTo(119);
        assertThat(c.nntp().tls()).isEqualTo(NntpConfig.Tls.FALSE);
        assertThat(c.nntp().anonymous()).isTrue();
        assertThat(c.nntp().maxConnections()).isEqualTo(4);
        assertThat(c.nntp().reservedForBodies()).isEqualTo(1);
        assertThat(c.sync().chunkSize()).isEqualTo(5000);
        assertThat(c.sync().intervalMinutes()).isEqualTo(15);
        assertThat(c.groups()).containsExactly("eternal-september.*");
        assertThat(c.api().port()).isEqualTo(8080);
    }

    @Test
    void theShippedExampleFileIsValid() throws Exception {
        java.nio.file.Path example = java.nio.file.Path.of("../config/config.example.yml");
        if (java.nio.file.Files.exists(example)) {
            assertThat(ConfigLoader.load(example).nntp().host()).isNotBlank();
        }
    }

    @Test
    void tlsAcceptsQuotedFalse() {
        AppConfig c = ConfigLoader.parse(VALID.replace("tls: false", "tls: \"false\""), "test");
        assertThat(c.nntp().tls()).isEqualTo(NntpConfig.Tls.FALSE);
    }

    @Test
    void tlsModesNotYetImplementedAreRejected() {
        assertThatThrownBy(() -> ConfigLoader.parse(VALID.replace("tls: false", "tls: starttls"), "test"))
                .isInstanceOf(ConfigException.class)
                .hasMessageContaining("nntp.tls")
                .hasMessageContaining("not implemented");
    }

    @Test
    void reportsEveryProblemAtOnce() {
        String bad = VALID
                .replace("port: 119", "port: 0")
                .replace("chunkSize: 5000", "chunkSize: 50")
                .replace("maxAttemptsPerChunk: 5", "maxAttemptsPerChunk: lots")
                .replace("  port: 8080", "  port: 8080\n  extra: 1");
        ConfigException e = catchThrowableOfType(ConfigException.class, () -> ConfigLoader.parse(bad, "test"));
        assertThat(e.problems()).hasSize(4);
        assertThat(e.getMessage())
                .contains("nntp.port must be between 1 and 65535, got 0")
                .contains("sync.chunkSize must be between 100 and 100000, got 50")
                .contains("sync.maxAttemptsPerChunk must be a whole number")
                .contains("api.extra is not a known setting");
    }

    @Test
    void reservedForBodiesMustBeBelowMaxConnections() {
        String bad = VALID.replace("reservedForBodies: 1", "reservedForBodies: 4");
        assertThatThrownBy(() -> ConfigLoader.parse(bad, "test"))
                .isInstanceOf(ConfigException.class)
                .hasMessageContaining("nntp.reservedForBodies must be less than nntp.maxConnections (4 >= 4)");
    }

    @Test
    void missingSectionsAreReported() {
        ConfigException e = catchThrowableOfType(ConfigException.class,
                () -> ConfigLoader.parse("groups: []\n", "test"));
        assertThat(e.problems()).containsExactlyInAnyOrder(
                "nntp section is missing", "sync section is missing", "api section is missing");
    }

    @Test
    void usernameWithoutPasswordIsRejected() {
        String bad = VALID.replace("username: null", "username: alice");
        assertThatThrownBy(() -> ConfigLoader.parse(bad, "test"))
                .hasMessageContaining("nntp.password is required when nntp.username is set");
    }

    @Test
    void passwordIsNotPrinted() {
        AppConfig c = ConfigLoader.parse(VALID
                .replace("username: null", "username: alice")
                .replace("password: null", "password: s3cret"), "test");
        assertThat(c.toString()).doesNotContain("s3cret");
    }

    @Test
    void invalidYamlIsReported() {
        assertThatThrownBy(() -> ConfigLoader.parse("nntp: [unclosed", "test"))
                .isInstanceOf(ConfigException.class)
                .hasMessageContaining("not valid YAML");
    }
}
