// Day boundaries in the time zone of the user's profile, as the administration shows times in it.
function partsIn(date, timeZone) {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone,
        hourCycle: 'h23',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    }).formatToParts(date);

    return Object.fromEntries(parts.map(({ type, value }) => [type, value]));
}

function offsetAt(timestamp, timeZone) {
    const p = partsIn(new Date(timestamp), timeZone);
    const wallClock = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);

    return wallClock - Math.floor(timestamp / 1000) * 1000;
}

/**
 * @param {string|null} day `YYYY-MM-DD`, anything after it is ignored
 * @param {'start'|'end'} boundary
 */
export function dayBoundary(day, boundary, timeZone) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(day ?? '');

    if (!match) {
        return null;
    }

    const [, year, month, date] = match.map(Number);
    const wallClock = boundary === 'end'
        ? Date.UTC(year, month - 1, date, 23, 59, 59, 999)
        : Date.UTC(year, month - 1, date);
    // The offset at the guess can differ from the one at the result around a clock change.
    const guess = wallClock - offsetAt(wallClock, timeZone);

    return new Date(wallClock - offsetAt(guess, timeZone)).toISOString();
}

/** The start of the day `days` before today; 0 is today. */
export function startOfDaysAgo(days, timeZone, now = new Date()) {
    const p = partsIn(now, timeZone);
    const day = new Date(Date.UTC(p.year, p.month - 1, p.day - days)).toISOString();

    return dayBoundary(day, 'start', timeZone);
}
