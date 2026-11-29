package reader.api;

import java.util.Optional;
import java.util.OptionalLong;

/** Read access to cached bodies (technical-spec §5.8). Phase 2 serves from the cache only. */
public interface BodyStore {

    boolean groupExists(String group);

    /** The message pk filed under {@code number} in {@code group}, if any. */
    OptionalLong messagePkByArticle(String group, long number);

    OptionalLong messagePkByMessageId(String messageId);

    Optional<CachedBody> body(long messagePk);

    /** A row of {@code message_bodies} joined to its Message-ID. {@code fetchedAt} is ISO-8601 UTC. */
    record CachedBody(String messageId, String headers, String body, String fetchedAt) {
    }

    /** A store with nothing in it, for when no database is wired (tests of other routes). */
    BodyStore EMPTY = new BodyStore() {
        @Override
        public boolean groupExists(String group) {
            return false;
        }

        @Override
        public OptionalLong messagePkByArticle(String group, long number) {
            return OptionalLong.empty();
        }

        @Override
        public OptionalLong messagePkByMessageId(String messageId) {
            return OptionalLong.empty();
        }

        @Override
        public Optional<CachedBody> body(long messagePk) {
            return Optional.empty();
        }
    };
}
