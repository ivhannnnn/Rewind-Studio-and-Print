/* Side menu: stay open on the next page after a menu link is clicked.
   A new page does not know where the mouse is until it moves, so without
   this the menu would close and reopen. Runs before the menu is drawn;
   the opening and closing itself is in theme.css.
   On phones the menu stays open too, until the menu button closes it. */
(function () {
    var KEY = 'rsp_nav_open', root = document.documentElement, clicked = 0;
    var phone = window.matchMedia('(max-width: 768px)');
    try {
        clicked = Number(sessionStorage.getItem(KEY));
        sessionStorage.removeItem(KEY);
    } catch (e) { /* storage blocked: the menu simply starts closed */ }

    var stayOpen = Date.now() - clicked < 15000;
    if (stayOpen && phone.matches) {
        // Open it the moment it exists, so it does not slide in again.
        var openMenu = function () {
            var menu = document.getElementById('sidebar');
            if (!menu) return;
            menu.classList.add('open');
            watcher.disconnect();
        };
        var watcher = new MutationObserver(openMenu);
        watcher.observe(root, { childList: true, subtree: true });
        document.addEventListener('DOMContentLoaded', function () {
            watcher.disconnect();
            var menu = document.getElementById('sidebar'), button = document.getElementById('sidebarToggle');
            if (button && menu) button.setAttribute('aria-expanded', menu.classList.contains('open'));
        });
    } else if (stayOpen) {
        root.classList.add('nav-open');
        // From the first mouse move on, hovering decides again.
        var release = function () {
            root.classList.remove('nav-open');
            document.removeEventListener('mousemove', release);
            root.removeEventListener('mouseleave', release);
        };
        document.addEventListener('mousemove', release);
        root.addEventListener('mouseleave', release);
    }

    document.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest('.sidebar nav a');
        // Only a normal mouse click: not the keyboard, not "open in new tab".
        if (!link || !e.detail || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        if (phone.matches && link.classList.contains('nav-logout')) return;   // logging in or out: start closed
        try { sessionStorage.setItem(KEY, Date.now()); } catch (err) { /* see above */ }
    });
})();
