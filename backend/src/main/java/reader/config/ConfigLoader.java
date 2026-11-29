package reader.config;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.dataformat.yaml.YAMLFactory;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.ArrayList;
import java.util.Iterator;
import java.util.List;
import java.util.Locale;
import java.util.Set;

/**
 * Reads config.yml into {@link AppConfig} and validates it (technical-spec §4.2).
 *
 * <p>The YAML is read as a tree and checked field by field, rather than bound straight onto the
 * records, so that one bad file reports every problem at once instead of stopping at the first.
 * It also lets {@code tls: false} (a YAML boolean) sit alongside {@code tls: implicit}.
 */
public final class ConfigLoader {

    public static final Path DEFAULT_PATH = Path.of("/config/config.yml");

    private static final ObjectMapper YAML = new ObjectMapper(new YAMLFactory());

    private static final Set<String> TOP_KEYS = Set.of("nntp", "sync", "groups", "api");
    private static final Set<String> NNTP_KEYS = Set.of("host", "port", "tls", "username", "password",
            "maxConnections", "reservedForBodies", "connectTimeoutSeconds", "readTimeoutSeconds");
    private static final Set<String> SYNC_KEYS = Set.of("intervalMinutes", "chunkSize",
            "maxAttemptsPerChunk", "backoffBaseSeconds", "insertBatchSize");
    private static final Set<String> API_KEYS = Set.of("port");

    private ConfigLoader() {
    }

    public static AppConfig load(Path path) {
        String yaml;
        try {
            yaml = Files.readString(path);
        } catch (IOException e) {
            throw new ConfigException(path.toString(), List.of("cannot read file: " + e));
        }
        return parse(yaml, path.toString());
    }

    public static AppConfig parse(String yaml, String source) {
        JsonNode root;
        try {
            root = YAML.readTree(yaml);
        } catch (IOException e) {
            throw new ConfigException(source, List.of("not valid YAML: " + e.getMessage()));
        }
        if (root == null || root.isMissingNode() || root.isNull()) {
            throw new ConfigException(source, List.of("file is empty"));
        }
        if (!root.isObject()) {
            throw new ConfigException(source, List.of("top level must be a mapping"));
        }
        Fields f = new Fields();
        f.unknownKeys(root, "", TOP_KEYS);

        JsonNode n = f.section(root, "nntp", NNTP_KEYS);
        String host = f.requiredString(n, "nntp.host");
        int port = f.requiredInt(n, "nntp.port", 1, 65535);
        NntpConfig.Tls tls = f.tls(n, "nntp.tls");
        String username = f.optionalString(n, "nntp.username");
        String password = f.optionalString(n, "nntp.password");
        int maxConnections = f.requiredInt(n, "nntp.maxConnections", 1, 64);
        int reservedForBodies = f.requiredInt(n, "nntp.reservedForBodies", 0, 63);
        int connectTimeout = f.requiredInt(n, "nntp.connectTimeoutSeconds", 1, 600);
        int readTimeout = f.requiredInt(n, "nntp.readTimeoutSeconds", 1, 3600);
        if (f.ok("nntp.maxConnections") && f.ok("nntp.reservedForBodies")
                && reservedForBodies >= maxConnections) {
            f.problem("nntp.reservedForBodies must be less than nntp.maxConnections ("
                    + reservedForBodies + " >= " + maxConnections + ")");
        }
        if (username != null && password == null) {
            f.problem("nntp.password is required when nntp.username is set");
        }
        if (username == null && password != null) {
            f.problem("nntp.username is required when nntp.password is set");
        }

        JsonNode s = f.section(root, "sync", SYNC_KEYS);
        int interval = f.requiredInt(s, "sync.intervalMinutes", 0, 10080);
        int chunkSize = f.requiredInt(s, "sync.chunkSize", 100, 100_000);
        int maxAttempts = f.requiredInt(s, "sync.maxAttemptsPerChunk", 1, 100);
        int backoffBase = f.requiredInt(s, "sync.backoffBaseSeconds", 1, 600);
        int insertBatch = f.requiredInt(s, "sync.insertBatchSize", 1, 10_000);

        List<String> groups = f.groups(root);

        JsonNode a = f.section(root, "api", API_KEYS);
        int apiPort = f.requiredInt(a, "api.port", 1, 65535);

        if (!f.problems.isEmpty()) {
            throw new ConfigException(source, f.problems);
        }
        return new AppConfig(
                new NntpConfig(host, port, tls, username, password, maxConnections,
                        reservedForBodies, connectTimeout, readTimeout),
                new SyncConfig(interval, chunkSize, maxAttempts, backoffBase, insertBatch),
                groups,
                new ApiConfig(apiPort));
    }

    /** Collects problems while reading fields. */
    private static final class Fields {
        final List<String> problems = new ArrayList<>();
        private final List<String> failed = new ArrayList<>();

        void problem(String message) {
            problems.add(message);
        }

        void fail(String field, String message) {
            failed.add(field);
            problems.add(field + " " + message);
        }

        boolean ok(String field) {
            return !failed.contains(field);
        }

        void unknownKeys(JsonNode node, String prefix, Set<String> allowed) {
            for (Iterator<String> it = node.fieldNames(); it.hasNext(); ) {
                String key = it.next();
                if (!allowed.contains(key)) {
                    problems.add(prefix + key + " is not a known setting");
                }
            }
        }

        /** Returns the section, or an empty object if it is missing or the wrong shape. */
        JsonNode section(JsonNode root, String name, Set<String> keys) {
            JsonNode node = root.get(name);
            if (node == null || node.isNull()) {
                problems.add(name + " section is missing");
                return YAML.createObjectNode().put("__missing", true);
            }
            if (!node.isObject()) {
                problems.add(name + " must be a mapping");
                return YAML.createObjectNode().put("__missing", true);
            }
            unknownKeys(node, name + ".", keys);
            return node;
        }

        private static boolean missingSection(JsonNode section) {
            return section.has("__missing");
        }

        private static JsonNode value(JsonNode section, String field) {
            return section.get(field.substring(field.indexOf('.') + 1));
        }

        String requiredString(JsonNode section, String field) {
            if (missingSection(section)) {
                failed.add(field);
                return null;
            }
            JsonNode v = value(section, field);
            if (v == null || v.isNull()) {
                fail(field, "is required");
                return null;
            }
            if (!v.isTextual() || v.asText().isBlank()) {
                fail(field, "must be a non-empty string");
                return null;
            }
            return v.asText().trim();
        }

        String optionalString(JsonNode section, String field) {
            JsonNode v = value(section, field);
            if (v == null || v.isNull()) {
                return null;
            }
            if (!v.isTextual()) {
                fail(field, "must be a string or null");
                return null;
            }
            return v.asText().isEmpty() ? null : v.asText();
        }

        int requiredInt(JsonNode section, String field, int min, int max) {
            if (missingSection(section)) {
                failed.add(field);
                return 0;
            }
            JsonNode v = value(section, field);
            if (v == null || v.isNull()) {
                fail(field, "is required");
                return 0;
            }
            if (!v.isIntegralNumber() || !v.canConvertToInt()) {
                fail(field, "must be a whole number, got '" + v.asText() + "'");
                return 0;
            }
            int i = v.intValue();
            if (i < min || i > max) {
                fail(field, "must be between " + min + " and " + max + ", got " + i);
                return 0;
            }
            return i;
        }

        NntpConfig.Tls tls(JsonNode section, String field) {
            if (missingSection(section)) {
                return null;
            }
            JsonNode v = value(section, field);
            if (v == null || v.isNull() || (v.isBoolean() && !v.booleanValue())) {
                return NntpConfig.Tls.FALSE;
            }
            String text = v.asText().trim().toLowerCase(Locale.ROOT);
            NntpConfig.Tls tls = switch (text) {
                case "false", "no", "off" -> NntpConfig.Tls.FALSE;
                case "implicit" -> NntpConfig.Tls.IMPLICIT;
                case "starttls" -> NntpConfig.Tls.STARTTLS;
                default -> null;
            };
            if (tls == null) {
                fail(field, "must be false, implicit or starttls, got '" + v.asText() + "'");
                return null;
            }
            if (tls != NntpConfig.Tls.FALSE) {
                fail(field, "'" + text + "' is not implemented yet; only false is supported");
                return null;
            }
            return tls;
        }

        List<String> groups(JsonNode root) {
            JsonNode node = root.get("groups");
            List<String> out = new ArrayList<>();
            if (node == null || node.isNull()) {
                return out;
            }
            if (!node.isArray()) {
                problems.add("groups must be a list of wildmat patterns");
                return out;
            }
            for (int i = 0; i < node.size(); i++) {
                JsonNode g = node.get(i);
                if (!g.isTextual() || g.asText().isBlank()) {
                    problems.add("groups[" + i + "] must be a non-empty string");
                } else if (g.asText().trim().chars().anyMatch(Character::isWhitespace)) {
                    problems.add("groups[" + i + "] must not contain whitespace: '" + g.asText() + "'");
                } else {
                    out.add(g.asText().trim());
                }
            }
            return out;
        }
    }
}
