package reader.config;

/** Sync settings (technical-spec §4.2). */
public record SyncConfig(
        int intervalMinutes,
        int chunkSize,
        int maxAttemptsPerChunk,
        int backoffBaseSeconds,
        int insertBatchSize) {
}
