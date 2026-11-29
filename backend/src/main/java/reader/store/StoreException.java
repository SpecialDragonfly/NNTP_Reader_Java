package reader.store;

/** Unchecked wrapper for JDBC failures; the API maps it to 500 internal_error. */
public final class StoreException extends RuntimeException {
    public StoreException(Throwable cause) {
        super(cause);
    }
}
