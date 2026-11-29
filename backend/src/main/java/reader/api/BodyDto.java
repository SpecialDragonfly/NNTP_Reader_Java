package reader.api;

/** Body response (technical-spec §5.11). Field order is the JSON order. */
public record BodyDto(String messageId, String headers, String body, String fetchedAt, boolean cached) {

    static BodyDto fromCache(BodyStore.CachedBody b) {
        return new BodyDto(b.messageId(), b.headers(), b.body(), b.fetchedAt(), true);
    }
}
