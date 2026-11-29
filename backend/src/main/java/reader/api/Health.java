package reader.api;

/** The components {@code /health} reports on. */
public interface Health {
    /** True if the database answers. Must not throw. */
    boolean dbHealthy();
}
