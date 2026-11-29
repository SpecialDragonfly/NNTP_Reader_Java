package reader;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import reader.api.ApiServer;
import reader.config.AppConfig;
import reader.config.ConfigException;
import reader.config.ConfigLoader;
import reader.config.DbEnv;
import reader.nntp.Probe;
import reader.store.BodyRepo;
import reader.store.Database;

import java.nio.file.Path;
import java.util.Arrays;

/**
 * Entry point.
 * <ul>
 *   <li>{@code java -jar nntp-reader.jar [config.yml]} runs the backend.</li>
 *   <li>{@code java -jar nntp-reader.jar probe [group]} prints what the NNTP server says, then exits.</li>
 * </ul>
 * The config path comes from the argument, then {@code CONFIG_PATH}, then {@code /config/config.yml}.
 */
public final class App {

    private static final Logger log = LoggerFactory.getLogger(App.class);

    static final int EXIT_CONFIG = 2;
    static final int EXIT_STARTUP = 3;

    private App() {
    }

    public static void main(String[] args) {
        if (args.length > 0 && args[0].equals("probe")) {
            System.exit(probe(Arrays.copyOfRange(args, 1, args.length)));
        }
        serve(args);
    }

    private static int probe(String[] args) {
        AppConfig cfg = loadConfigOrExit(null);
        String group = args.length > 0 ? args[0] : null;
        return new Probe(cfg.nntp(), cfg.groups(), System.out).run(group);
    }

    private static void serve(String[] args) {
        AppConfig cfg = loadConfigOrExit(args.length > 0 ? args[0] : null);
        DbEnv dbEnv;
        try {
            dbEnv = DbEnv.from(System.getenv());
        } catch (ConfigException e) {
            log.error("{}", e.getMessage());
            System.exit(EXIT_CONFIG);
            return;
        }
        log.info("Config OK: {}", cfg);

        Database db;
        try {
            db = Database.start(dbEnv);
        } catch (RuntimeException e) {
            log.error("Cannot start database layer: {}", e.toString(), e);
            System.exit(EXIT_STARTUP);
            return;
        }
        ApiServer api = ApiServer.start(cfg.api().port(), db::isHealthy, new BodyRepo(db.dataSource()));

        Runtime.getRuntime().addShutdownHook(new Thread(() -> {
            log.info("Shutting down");
            api.close();
            db.close();
        }, "shutdown"));
        log.info("Backend started");
    }

    private static AppConfig loadConfigOrExit(String argPath) {
        Path path = configPath(argPath);
        try {
            return ConfigLoader.load(path);
        } catch (ConfigException e) {
            log.error("{}", e.getMessage());
            System.exit(EXIT_CONFIG);
            return null;
        }
    }

    static Path configPath(String argPath) {
        if (argPath != null && !argPath.isBlank()) {
            return Path.of(argPath);
        }
        String env = System.getenv("CONFIG_PATH");
        if (env != null && !env.isBlank()) {
            return Path.of(env);
        }
        return ConfigLoader.DEFAULT_PATH;
    }
}
