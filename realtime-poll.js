/**
 * realtime-poll.js
 * Shared helper for "live" list pages. Polls realtime_status.php every few
 * seconds; if the fields this page cares about change compared to the
 * baseline captured on the page's own first poll, the page reloads itself
 * so newly approved bookings, payments, or messages show up without the
 * visitor having to press refresh.
 *
 * Skips reloading (but keeps polling) while the visitor is actively typing
 * into an input/textarea/select, so an in-progress reject reason or reply
 * draft never gets wiped out by a surprise reload. The pending change is
 * remembered and applied on the next poll once they're done typing.
 *
 * Usage: include this file, then call
 *   startRealtimePoll(['bookings_signature']);
 * with whichever field name(s) from realtime_status.php's JSON response
 * matter for that page. Multiple fields can be combined, e.g.
 *   startRealtimePoll(['unread_messages', 'contact_signature']);
 */
function startRealtimePoll(fields, intervalMs) {
    intervalMs = intervalMs || 5000;
    let baseline = null;

    async function poll() {
        try {
            const res = await fetch('realtime_status.php', { credentials: 'same-origin' });
            if (!res.ok) return; // e.g. 401 if the session expired — just stop reacting, don't reload into a login redirect loop
            const data = await res.json();
            if (!data.success) return;

            const snapshot = fields.map((f) => data[f]).join('|');

            if (baseline === null) {
                baseline = snapshot; // first poll just establishes the starting point
                return;
            }

            if (snapshot !== baseline) {
                const active = document.activeElement;
                const isTyping = active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName);
                if (!isTyping) {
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