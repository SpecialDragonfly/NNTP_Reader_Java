package reader.api;

import io.javalin.Javalin;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;

import java.net.URI;
import java.net.URLEncoder;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;
import java.nio.charset.StandardCharsets;
import java.util.HashMap;
import java.util.Map;
import java.util.Optional;
import java.util.OptionalLong;

import static org.assertj.core.api.Assertions.assertThat;

class BodyRoutesTest {

    private static final long BIG = 4_294_967_297L; // 2^32 + 1: must survive as a long end to end

    /** In-memory store: group "mock.big" files article BIG as pk 7 (cached) and 4 as pk 8 (not cached). */
    private static final class FakeStore implements BodyStore {
        final Map<Long, CachedBody> cached = new HashMap<>();
        long lastNumber = -1;

        @Override
        public boolean groupExists(String group) {
            return group.equals("mock.big");
        }

        @Override
        public OptionalLong messagePkByArticle(String group, long number) {
            lastNumber = number;
            if (number == BIG) {
                return OptionalLong.of(7);
            }
            return number == 4 ? OptionalLong.of(8) : OptionalLong.empty();
        }

        @Override
        public OptionalLong messagePkByMessageId(String messageId) {
            return messageId.equals("<a/b%c@mock.invalid>") ? OptionalLong.of(7) : OptionalLong.empty();
        }

        @Override
        public Optional<CachedBody> body(long messagePk) {
            return Optional.ofNullable(cached.get(messagePk));
        }
    }

    private final FakeStore store = new FakeStore();
    private final Javalin app = ApiServer.create(() -> true, store).start(0);
    private final HttpClient http = HttpClient.newHttpClient();

    {
        store.cached.put(7L, new BodyStore.CachedBody("<a/b%c@mock.invalid>", "Subject: hi\r\n", "Hello\n",
                "2026-11-29T15:00:00.123Z"));
    }

    @AfterEach
    void stop() {
        app.stop();
    }

    private HttpResponse<String> get(String path) throws Exception {
        return http.send(HttpRequest.newBuilder(URI.create("http://localhost:" + app.port() + path)).build(),
                HttpResponse.BodyHandlers.ofString());
    }

    private static final String EXPECTED = "{\"messageId\":\"<a/b%c@mock.invalid>\",\"headers\":\"Subject: hi\\r\\n\","
            + "\"body\":\"Hello\\n\",\"fetchedAt\":\"2026-11-29T15:00:00.123Z\",\"cached\":true}";

    @Test
    void bodyByArticleNumberAbove2To32() throws Exception {
        HttpResponse<String> r = get("/groups/mock.big/articles/" + BIG + "/body");
        assertThat(r.statusCode()).isEqualTo(200);
        assertThat(r.body()).isEqualTo(EXPECTED);
        assertThat(store.lastNumber).isEqualTo(BIG);
    }

    @Test
    void bodyByMessageIdWithAwkwardCharacters() throws Exception {
        String enc = URLEncoder.encode("<a/b%c@mock.invalid>", StandardCharsets.UTF_8);
        HttpResponse<String> r = get("/messages/" + enc + "/body");
        assertThat(r.statusCode()).isEqualTo(200);
        assertThat(r.body()).isEqualTo(EXPECTED);
    }

    @Test
    void unknownGroup() throws Exception {
        HttpResponse<String> r = get("/groups/no.such/articles/1/body");
        assertThat(r.statusCode()).isEqualTo(404);
        assertThat(r.body()).contains("\"error\":\"unknown_group\"");
    }

    @Test
    void unknownArticle() throws Exception {
        for (String n : new String[] {"5", "abc", "-1", "99999999999999999999", "1e3"}) {
            HttpResponse<String> r = get("/groups/mock.big/articles/" + n + "/body");
            assertThat(r.statusCode()).as(n).isEqualTo(404);
            assertThat(r.body()).as(n).contains("\"error\":\"unknown_article\"");
        }
    }

    @Test
    void unknownMessageId() throws Exception {
        HttpResponse<String> r = get("/messages/%3Cnope%40x%3E/body");
        assertThat(r.statusCode()).isEqualTo(404);
        assertThat(r.body()).contains("\"error\":\"unknown_article\"");
    }

    @Test
    void knownButNotCached() throws Exception {
        HttpResponse<String> r = get("/groups/mock.big/articles/4/body");
        assertThat(r.statusCode()).isEqualTo(404);
        assertThat(r.body()).contains("\"error\":\"not_cached\"");
    }

    @Test
    void parseArticleNumber() {
        assertThat(ApiServer.parseArticleNumber("0000001321")).isEqualTo(1321);
        assertThat(ApiServer.parseArticleNumber(String.valueOf(Long.MAX_VALUE))).isEqualTo(Long.MAX_VALUE);
        assertThat(ApiServer.parseArticleNumber("9223372036854775808")).isEqualTo(-1);
        assertThat(ApiServer.parseArticleNumber("+1")).isEqualTo(-1);
        assertThat(ApiServer.parseArticleNumber("")).isEqualTo(-1);
    }
}
