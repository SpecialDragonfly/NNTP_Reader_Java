package reader.store;

import org.junit.jupiter.api.Test;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;
import java.util.stream.Stream;

import static org.assertj.core.api.Assertions.assertThat;

/** technical-spec §5.9: article numbers and pks never pass through int in the store layer. */
class NumberRulesTest {

    @Test
    void storeLayerNeverUsesIntAccessors() throws IOException {
        Path dir = Path.of("src/main/java/reader/store");
        assertThat(dir).isDirectory();
        try (Stream<Path> files = Files.walk(dir)) {
            List<String> offenders = files.filter(p -> p.toString().endsWith(".java"))
                    .flatMap(p -> {
                        try {
                            String src = Files.readString(p);
                            return Stream.of("getInt(", "setInt(")
                                    .filter(src::contains)
                                    .map(m -> p.getFileName() + " uses " + m);
                        } catch (IOException e) {
                            throw new RuntimeException(e);
                        }
                    })
                    .toList();
            assertThat(offenders).isEmpty();
        }
    }
}
