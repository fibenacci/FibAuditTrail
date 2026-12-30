/**
 * Calls `load` every `interval` milliseconds while the document is visible, and at once when it becomes
 * visible again.
 *
 * @returns {Function} stops it
 */
export function startPolling(load, interval, doc = document, timers = globalThis) {
    const loadIfVisible = () => {
        if (!doc.hidden) {
            load();
        }
    };
    const timer = timers.setInterval(loadIfVisible, interval);

    doc.addEventListener('visibilitychange', loadIfVisible);

    return () => {
        timers.clearInterval(timer);
        doc.removeEventListener('visibilitychange', loadIfVisible);
    };
}
