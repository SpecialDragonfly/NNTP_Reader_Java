package reader.nntp;

import org.apache.commons.net.io.DotTerminatedMessageReader;
import org.apache.commons.net.nntp.NNTPClient;
import org.apache.commons.net.nntp.NNTPReply;
import reader.config.NntpConfig;

import java.io.BufferedReader;
import java.io.IOException;
import java.io.PrintStream;
import java.time.Duration;
import java.util.ArrayList;
import java.util.List;

/**
 * One-shot check of what the configured server actually says (technical-spec §10, Phase 1).
 * Prints raw replies so the findings can be written up in docs/provider-notes.md.
 */
public final class Probe {

    // RFC 3977 response codes not defined in commons-net NNTPReply.
    private static final int CAPABILITIES_FOLLOW = 101;
    private static final int LIST_FOLLOWS = 215;
    private static final int OVERVIEW_FOLLOWS = 224;

    private static final int OVER_COUNT = 5;

    private final NntpConfig cfg;
    private final List<String> patterns;
    private final PrintStream out;

    public Probe(NntpConfig cfg, List<String> patterns, PrintStream out) {
        this.cfg = cfg;
        this.patterns = patterns.isEmpty() ? List.of("*") : patterns;
        this.out = out;
    }

    /** Returns a process exit code: 0 on success. */
    public int run(String requestedGroup) {
        RawClient c = new RawClient();
        c.setConnectTimeout((int) Duration.ofSeconds(cfg.connectTimeoutSeconds()).toMillis());
        c.setDefaultTimeout((int) Duration.ofSeconds(cfg.readTimeoutSeconds()).toMillis());
        try {
            out.printf("== Connecting to %s:%d (tls=%s, %s)%n", cfg.host(), cfg.port(),
                    cfg.tls().name().toLowerCase(), cfg.anonymous() ? "anonymous" : "user " + cfg.username());
            long t0 = System.nanoTime();
            c.connect(cfg.host(), cfg.port());
            out.printf("<< %s   (connected in %d ms)%n", c.getReplyString().strip(),
                    (System.nanoTime() - t0) / 1_000_000);

            if (!cfg.anonymous()) {
                boolean ok = c.authenticate(cfg.username(), cfg.password());
                out.printf("== AUTHINFO USER/PASS: %s%n", ok ? "accepted" : "REJECTED " + c.getReplyString().strip());
                if (!ok) {
                    return 1;
                }
            }

            multiline(c, "CAPABILITIES", CAPABILITIES_FOLLOW, Integer.MAX_VALUE);
            multiline(c, "LIST OVERVIEW.FMT", LIST_FOLLOWS, Integer.MAX_VALUE);

            String chosen = requestedGroup;
            for (String pattern : patterns) {
                List<String> active = multiline(c, "LIST ACTIVE " + pattern,
                        LIST_FOLLOWS, Integer.MAX_VALUE);
                if (chosen == null) {
                    chosen = firstNonEmpty(active);
                }
            }
            if (chosen == null) {
                out.println("== No non-empty group found; skipping GROUP/OVER");
                return 0;
            }

            int code = command(c, "GROUP " + chosen);
            if (code != NNTPReply.GROUP_SELECTED) {
                return 1;
            }
            String[] g = c.getReplyString().strip().split("\\s+");
            long low = Long.parseLong(g[2]);
            long high = Long.parseLong(g[3]);
            long from = Math.max(low, high - (OVER_COUNT - 1));
            String range = from + "-" + high;
            List<String> over = multiline(c, "OVER " + range, OVERVIEW_FOLLOWS, Integer.MAX_VALUE);
            if (over == null) {
                multiline(c, "XOVER " + range, OVERVIEW_FOLLOWS, Integer.MAX_VALUE);
            }
            command(c, "DATE");
            command(c, "QUIT");
            out.println("== Done");
            return 0;
        } catch (IOException | RuntimeException e) {
            out.println("!! Probe failed: " + e);
            return 1;
        } finally {
            if (c.isConnected()) {
                try {
                    c.disconnect();
                } catch (IOException ignored) {
                    // nothing useful to do
                }
            }
        }
    }

    /** First LIST ACTIVE line whose high water mark is at or above its low water mark. */
    static String firstNonEmpty(List<String> activeLines) {
        if (activeLines == null) {
            return null;
        }
        for (String line : activeLines) {
            String[] f = line.trim().split("\\s+");
            if (f.length < 3) {
                continue;
            }
            try {
                long high = Long.parseLong(f[1]);
                long low = Long.parseLong(f[2]);
                if (high > 0 && high >= low) {
                    return f[0];
                }
            } catch (NumberFormatException ignored) {
                // skip malformed lines
            }
        }
        return null;
    }

    private int command(RawClient c, String cmd) throws IOException {
        out.println(">> " + cmd);
        int code = c.sendCommand(cmd);
        out.println("<< " + c.getReplyString().strip());
        return code;
    }

    /** Sends a command; if the reply is the expected multiline code, prints and returns its lines. */
    private List<String> multiline(RawClient c, String cmd, int expected, int maxLines) throws IOException {
        int code = command(c, cmd);
        if (code != expected) {
            return null;
        }
        List<String> lines = c.readMultiline();
        int shown = 0;
        for (String line : lines) {
            if (shown++ >= maxLines) {
                out.printf("   ... (%d more lines)%n", lines.size() - maxLines);
                break;
            }
            out.println("   " + line);
        }
        out.println("   . (" + lines.size() + " lines)");
        return lines;
    }

    /** Exposes the dot-terminated body that follows a multiline reply. */
    private static final class RawClient extends NNTPClient {
        List<String> readMultiline() throws IOException {
            List<String> lines = new ArrayList<>();
            try (BufferedReader r = new BufferedReader(new DotTerminatedMessageReader(_reader_))) {
                String line;
                while ((line = r.readLine()) != null) {
                    lines.add(line);
                }
            }
            return lines;
        }
    }
}
