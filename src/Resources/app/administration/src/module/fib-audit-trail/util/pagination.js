// Page math for total-count-mode 2, where no overall total is known.
export const PAGE_SIZES = [10, 25, 50, 75, 100];

/** The total counts from the current page's offset on, so more than one page of it means another follows. */
export function hasNextPage(total, limit) {
    return total > limit;
}

/** Where to go from a page that has run past the end, for example after entries expired, or null. */
export function fallbackPage(page, rowCount) {
    return page > 1 && rowCount === 0 ? 1 : null;
}
