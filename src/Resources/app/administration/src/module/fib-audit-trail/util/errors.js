/** A failed request is notified only; anything else is a defect and has to reach the console. */
export function rethrowUnexpected(error) {
    if (!error?.response) {
        throw error;
    }
}
