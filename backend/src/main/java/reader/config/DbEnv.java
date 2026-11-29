package reader.config;

import java.util.ArrayList;
import java.util.List;
import java.util.Map;

/**
 * Database connection settings. These come only from the environment (technical-spec T3),
 * never from config.yml.
 */
public record DbEnv(String host, int port, String name, String user, String password) {

    public static final List<String> REQUIRED =
            List.of("DB_HOST", "DB_PORT", "DB_NAME", "DB_USER", "DB_PASSWORD");

    /** Reads the five DB_* variables. Throws listing every one that is missing, blank or invalid. */
    public static DbEnv from(Map<String, String> env) {
        List<String> missing = new ArrayList<>();
        for (String key : REQUIRED) {
            String value = env.get(key);
            if (value == null || value.isBlank()) {
                missing.add(key);
            }
        }
        if (!missing.isEmpty()) {
            throw new ConfigException("environment",
                    List.of("missing environment variable(s): " + String.join(", ", missing)));
        }
        int port;
        try {
            port = Integer.parseInt(env.get("DB_PORT").trim());
        } catch (NumberFormatException e) {
            port = -1;
        }
        if (port < 1 || port > 65535) {
            throw new ConfigException("environment",
                    List.of("DB_PORT must be a port number (1..65535), got '" + env.get("DB_PORT") + "'"));
        }
        return new DbEnv(env.get("DB_HOST").trim(), port, env.get("DB_NAME").trim(),
                env.get("DB_USER"), env.get("DB_PASSWORD"));
    }

    /** All timestamps are UTC (technical-spec §6). */
    public String jdbcUrl() {
        return "jdbc:mysql://" + host + ":" + port + "/" + name
                + "?connectionTimeZone=UTC&forceConnectionTimeZoneToSession=true"
                + "&characterEncoding=UTF-8&rewriteBatchedStatements=true";
    }

    @Override
    public String toString() {
        return "DbEnv[host=" + host + ", port=" + port + ", name=" + name + ", user=" + user + ", password=***]";
    }
}
