package reader.config;

import java.util.List;

/** The whole of config.yml, validated (technical-spec §4.2). */
public record AppConfig(NntpConfig nntp, SyncConfig sync, List<String> groups, ApiConfig api) {

    public AppConfig {
        groups = List.copyOf(groups);
    }
}
