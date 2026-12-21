/**
 * How often an object still running is read again: the realtime events may be
 * missed (reconnection, event sent before the subscription), so they are not
 * the only source of its state.
 */
export const RUNNING_POLL_MS = 3_000;
export const RUNNING_POLL_REALTIME_MS = 30_000;
