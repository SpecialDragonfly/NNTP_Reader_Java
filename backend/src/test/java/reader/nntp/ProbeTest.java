package reader.nntp;

import org.junit.jupiter.api.Test;

import java.util.List;

import static org.assertj.core.api.Assertions.assertThat;

class ProbeTest {

    @Test
    void picksTheFirstGroupWithArticles() {
        assertThat(Probe.firstNonEmpty(List.of(
                "eternal-september.empty 0000000000 0000000001 y",
                "eternal-september.misc 0000004321 0000000100 y"))).isEqualTo("eternal-september.misc");
    }

    @Test
    void returnsNullWhenAllAreEmpty() {
        assertThat(Probe.firstNonEmpty(List.of("a.b 0 1 y"))).isNull();
        assertThat(Probe.firstNonEmpty(null)).isNull();
    }
}
