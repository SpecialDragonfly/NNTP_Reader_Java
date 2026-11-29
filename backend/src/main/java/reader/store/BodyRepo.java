package reader.store;

import reader.api.BodyStore;

import javax.sql.DataSource;
import java.sql.Connection;
import java.sql.PreparedStatement;
import java.sql.ResultSet;
import java.sql.SQLException;
import java.sql.Timestamp;
import java.time.ZoneOffset;
import java.time.format.DateTimeFormatter;
import java.util.Optional;
import java.util.OptionalLong;

/** JDBC access to cached bodies. Numbers are bound with setLong/getLong only (technical-spec §5.9). */
public final class BodyRepo implements BodyStore {

    private static final DateTimeFormatter ISO_MILLIS =
            DateTimeFormatter.ofPattern("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'");

    private final DataSource ds;

    public BodyRepo(DataSource ds) {
        this.ds = ds;
    }

    @Override
    public boolean groupExists(String group) {
        try (Connection c = ds.getConnection();
             PreparedStatement ps = c.prepareStatement("SELECT 1 FROM newsgroups WHERE name = ?")) {
            ps.setString(1, group);
            try (ResultSet rs = ps.executeQuery()) {
                return rs.next();
            }
        } catch (SQLException e) {
            throw new StoreException(e);
        }
    }

    @Override
    public OptionalLong messagePkByArticle(String group, long number) {
        String sql = "SELECT ga.message_pk FROM group_articles ga JOIN newsgroups g ON g.id = ga.group_id"
                + " WHERE g.name = ? AND ga.article_number = ?";
        try (Connection c = ds.getConnection(); PreparedStatement ps = c.prepareStatement(sql)) {
            ps.setString(1, group);
            ps.setLong(2, number);
            return singleLong(ps);
        } catch (SQLException e) {
            throw new StoreException(e);
        }
    }

    @Override
    public OptionalLong messagePkByMessageId(String messageId) {
        try (Connection c = ds.getConnection();
             PreparedStatement ps = c.prepareStatement(
                     "SELECT id FROM messages WHERE message_id = ? AND is_phantom = FALSE")) {
            ps.setString(1, messageId);
            return singleLong(ps);
        } catch (SQLException e) {
            throw new StoreException(e);
        }
    }

    @Override
    public Optional<CachedBody> body(long messagePk) {
        String sql = "SELECT m.message_id, b.headers_raw, b.body, b.fetched_at"
                + " FROM message_bodies b JOIN messages m ON m.id = b.message_pk WHERE b.message_pk = ?";
        try (Connection c = ds.getConnection(); PreparedStatement ps = c.prepareStatement(sql)) {
            ps.setLong(1, messagePk);
            try (ResultSet rs = ps.executeQuery()) {
                if (!rs.next()) {
                    return Optional.empty();
                }
                Timestamp fetched = rs.getTimestamp(4);
                // The connection runs in UTC (DbEnv), so the wall-clock value is already UTC.
                String fetchedAt = fetched.toLocalDateTime().atOffset(ZoneOffset.UTC).format(ISO_MILLIS);
                return Optional.of(new CachedBody(rs.getString(1), rs.getString(2), rs.getString(3), fetchedAt));
            }
        } catch (SQLException e) {
            throw new StoreException(e);
        }
    }

    private static OptionalLong singleLong(PreparedStatement ps) throws SQLException {
        try (ResultSet rs = ps.executeQuery()) {
            return rs.next() ? OptionalLong.of(rs.getLong(1)) : OptionalLong.empty();
        }
    }
}
