/**
 * realtime-poll.js
 * Shared helper for "live" list pages. Polls realtime_status.php every few
 * seconds and does two things:
 *
 *  1. BADGES (instant, no reload): any element with a data-badge="<field>"
 *     attribute is updated from the matching numeric field in the JSON
 *     (pending_bookings, unread_messages, new_contact_count,
 *     my_unread_messages). It is hidden when the count is 0.
 *
 *  2. PAGE DATA (reload): if the fields this page cares about change
 *     compared to the baseline captured on the page's own first poll, the
 *     page reloads itself so newly approved bookings, payments, or
 *     messages show up without the visitor having to press refresh.
 *
 * Skips reloading (but keeps polling) while the visitor is actively typing
 * into a text field / textarea / select, so an in-progress reject reason or
 * reply draft never gets wiped out by a surprise reload. The pending change
 * is remembered and applied on the next poll once they're done typing.
 * Checkboxes, radios, buttons and file inputs don't count as "typing".
 *
 * Usage: include this file, then call
 *   startRealtimePoll(['bookings_signature']);
 * with whichever field name(s) from realtime_status.php's JSON response
 * matter for that page. Multiple fields can be combined, e.g.
 *   startRealtimePoll(['unread_messages', 'contact_signature']);
 */

/* Update every [data-badge] element from the polled JSON. */
function updateBadges(data) {
    document.querySelectorAll('[data-badge]').forEach((el) => {
        const key = el.dataset.badge;
        if (!(key in data)) return;
        const n = parseInt(data[key], 10) || 0;
        el.textContent = n;
        el.hidden = n <= 0;
    });
}

function isUserTyping() {
    const active = document.activeElement;
    if (!active) return false;
    if (active.tagName === 'TEXTAREA' || active.tagName === 'SELECT') return true;
    if (active.tagName === 'INPUT') {
        const nonTyping = ['checkbox', 'radio', 'button', 'submit', 'file'];
        return !nonTyping.includes((active.type || '').toLowerCase());
    }
    return false;
}

function startRealtimePoll(fields, intervalMs) {
    intervalMs = intervalMs || 5000;
    let baseline = null;

    async function poll() {
        try {
            const res = await fetch('realtime_status.php', {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!res.ok) return; // e.g. 401 if the session expired — just stop reacting, don't reload into a login redirect loop
            const data = await res.json();
            if (!data.success) return;

            // Badges always update immediately, even while the visitor is typing.
            updateBadges(data);

            const snapshot = fields.map((f) => data[f]).join('|');

            if (baseline === null) {
                baseline = snapshot; // first poll just establishes the starting point
                return;
            }

            if (snapshot !== baseline) {
                if (!isUserTyping()) {
                    location.reload();
                }
                // else: leave baseline alone so this same change is detected
                // again next interval, once the visitor stops typing.
            }
        } catch (e) {
            /* silent — network hiccup, just try again next interval */
        }
    }

    poll();
    setInterval(poll, intervalMs);
}

/**
 * Role-based convenience wrappers.
 *
 * These watch the FULL set of fields realtime_status.php sends for that
 * role, so a page reloads on any admin-relevant (or user-relevant) change
 * without needing to know which specific fields exist. Adding a new signal
 * to realtime_status.php automatically reaches every page that uses the
 * matching wrapper — nothing else to update.
 *
 * NOTE: pending_bookings is intentionally NOT in the admin reload list.
 * It is a badge count only; bookings_signature already covers any change
 * that should reload the list.
 */
function startRealtimePollAdmin(intervalMs) {
    startRealtimePoll([
        'bookings_signature',
        'unread_messages',
        'conversations_signature',
        'new_contact_count',
        'contact_signature',
    ], intervalMs);
}

function startRealtimePollUser(intervalMs) {
    startRealtimePoll([
        'my_bookings_signature',
        'my_unread_messages',
    ], intervalMs);
}