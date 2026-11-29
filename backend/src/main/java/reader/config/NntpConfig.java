package reader.config;

/** NNTP provider settings (technical-spec §4.2). Article numbers never appear here. */
public record NntpConfig(
        String host,
        int port,
        Tls tls,
        String username,
        String password,
        int maxConnections,
        int reservedForBodies,
        int connectTimeoutSeconds,
        int readTimeoutSeconds) {

    public enum Tls { FALSE, IMPLICIT, STARTTLS }

    public boolean anonymous() {
        return username == null;
    }

    /** Never print the password. */
    @Override
    public String toString() {
        return "NntpConfig[host=" + host + ", port=" + port + ", tls=" + tls
                + ", username=" + username + ", password=" + (password == null ? "null" : "***")
                + ", maxConnections=" + maxConnections + ", reservedForBodies=" + reservedForBodies
                + ", connectTimeoutSeconds=" + connectTimeoutSeconds
                + ", readTimeoutSeconds=" + readTimeoutSeconds + "]";
    }
}
