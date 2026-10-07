<?php
/**
 * gallery_helpers.php — photo galleries for "Our Sample Works"
 *
 * This ONE file contains everything (photo scanning, pop-up markup, styles and
 * script). Upload it together with the gallery/ folder.
 *
 * Photos are read straight from folders, so there is nothing to edit in code
 * when you add or remove a photo:
 *
 *     gallery/event/     → "Event Services" gallery   (weddings, events)
 *     gallery/studio/    → "Studio Services" gallery  (portraits, debuts, grads)
 *
 * • Accepted files: .jpg .jpeg .png .webp
 * • Order: filename order — prefix with 01-, 02-, 03- to control the sequence.
 * • Caption: made from the filename ("03-bride-with-bouquet.jpg" → "Bride with bouquet").
 * • Optional faster grid: put a small copy (about 640px wide) with the SAME
 *   filename in a "thumbs" subfolder, e.g. gallery/event/thumbs/03-bride-with-bouquet.jpg.
 *   The grid uses it if it exists; the full-size photo opens on click.
 *
 * Check it is live: open the page, "View page source", and search for
 * "Gallery loaded" — it reports how many photos were found in each folder.
 *
 * Usage on a page:
 *     require_once __DIR__ . '/gallery_helpers.php';
 *     $galleries = rewind_galleries();                 // top of the page
 *     <?php rewind_gallery_styles(); ?>                // inside <head>
 *     rewind_gallery_count($galleries, 'event')        // on the sample cards
 *     <?php rewind_gallery_dialog($galleries); ?>      // once, just before </body>
 */

const REWIND_GALLERY_EXTS = ['jpg', 'jpeg', 'png', 'webp'];

/** The two galleries. Change a title or folder here if you ever need to. */
function rewind_galleries(): array
{
    $defs = [
        'event'  => ['title' => 'Event Services',  'folder' => 'gallery/event'],
        'studio' => ['title' => 'Studio Services', 'folder' => 'gallery/studio'],
    ];

    foreach ($defs as $key => $def) {
        $defs[$key]['photos'] = rewind_gallery_photos($def['folder']);
    }
    return $defs;
}

/** Number of photos in a gallery (0 if the key or folder doesn't exist). */
function rewind_gallery_count(array $galleries, string $key): int
{
    return isset($galleries[$key]) ? count($galleries[$key]['photos']) : 0;
}

/** Read one folder and return its photos in filename order. */
function rewind_gallery_photos(string $folder): array
{
    $dir = __DIR__ . '/' . $folder;
    if (!is_dir($dir)) {
        return [];
    }

    $files = scandir($dir) ?: [];
    natcasesort($files);

    $photos = [];
    foreach ($files as $file) {
        if ($file[0] === '.') {
            continue;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $path = $dir . '/' . $file;
        if (!in_array($ext, REWIND_GALLERY_EXTS, true) || !is_file($path)) {
            continue;
        }

        // Real dimensions let the browser reserve space before the image loads.
        $size = @getimagesize($path);
        if (!$size) {
            continue; // not a valid image — skip it rather than show a broken tile
        }

        $name = pathinfo($file, PATHINFO_FILENAME);
        $name = preg_replace('/^\d+[\s._-]*/', '', $name);   // drop "01-" style prefix
        $name = trim(str_replace(['-', '_'], ' ', $name));
        $caption = $name !== '' ? ucfirst($name) : 'Photo';

        $url = $folder . '/' . rawurlencode($file);
        $thumb = is_file($dir . '/thumbs/' . $file)
            ? $folder . '/thumbs/' . rawurlencode($file)
            : $url;

        $photos[] = [
            'src'     => $url,
            'thumb'   => $thumb,
            'width'   => $size[0],
            'height'  => $size[1],
            'caption' => $caption,
        ];
    }
    return $photos;
}

/** Print the gallery pop-up. Call once per page, just before </body>. */
function rewind_gallery_dialog(array $galleries)
{
    $e = function ($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    };
    ?>
<dialog class="gallery-dialog" id="galleryDialog" aria-labelledby="galleryTitle">
    <div class="gallery-shell">

        <div class="gallery-head">
            <div>
                <h2 class="gallery-title" id="galleryTitle" tabindex="-1"></h2>
                <p class="gallery-meta"></p>
            </div>
            <button type="button" class="gallery-close" data-gallery-close aria-label="Close gallery">
                <i class="fas fa-xmark" aria-hidden="true"></i>
            </button>
        </div>

        <!-- Photo grid: one block per gallery, JS shows the one that was clicked -->
        <div class="gallery-body">
            <?php foreach ($galleries as $key => $g): ?>
                <div class="gallery-grid" data-gallery-set="<?= $e($key) ?>" data-title="<?= $e($g['title']) ?>" hidden>
                    <?php if (!$g['photos']): ?>
                        <p class="gallery-empty">Photos are coming soon.</p>
                    <?php endif; ?>
                    <?php foreach ($g['photos'] as $p): ?>
                        <button type="button" class="gallery-thumb"
                                data-full="<?= $e($p['src']) ?>"
                                data-caption="<?= $e($p['caption']) ?>"
                                aria-label="View photo: <?= $e($p['caption']) ?>">
                            <img src="<?= $e($p['thumb']) ?>"
                                 width="<?= (int) $p['width'] ?>" height="<?= (int) $p['height'] ?>"
                                 alt="<?= $e($p['caption']) ?>"
                                 loading="lazy" decoding="async">
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Single-photo view -->
        <div class="gallery-viewer" hidden>
            <div class="gallery-stage">
                <img class="gallery-viewer-img" alt="">
                <button type="button" class="gallery-nav gallery-nav--prev" data-gallery-prev aria-label="Previous photo">
                    <i class="fas fa-chevron-left" aria-hidden="true"></i>
                </button>
                <button type="button" class="gallery-nav gallery-nav--next" data-gallery-next aria-label="Next photo">
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </button>
            </div>
            <div class="gallery-bar">
                <button type="button" class="gallery-back" data-gallery-back>
                    <i class="fas fa-table-cells-large" aria-hidden="true"></i> All photos
                </button>
                <p class="gallery-caption" aria-live="polite"></p>
                <p class="gallery-counter"></p>
            </div>
        </div>

    </div>
</dialog>
<!-- Gallery loaded: event=<?= rewind_gallery_count($galleries, 'event') ?> photos, studio=<?= rewind_gallery_count($galleries, 'studio') ?> photos -->
<script>
/* "Our Sample Works" galleries. Any element with data-gallery-open="event"
   (or "studio") opens that gallery. Works with or without native <dialog>. */
(function () {
    'use strict';

    var dialog = document.getElementById('galleryDialog');
    if (!dialog) return;

    var native = typeof dialog.showModal === 'function';   // false on older browsers → simple fallback

    var titleEl   = dialog.querySelector('.gallery-title');
    var metaEl    = dialog.querySelector('.gallery-meta');
    var bodyEl    = dialog.querySelector('.gallery-body');
    var sets      = dialog.querySelectorAll('[data-gallery-set]');
    var viewer    = dialog.querySelector('.gallery-viewer');
    var stage     = dialog.querySelector('.gallery-stage');
    var viewImg   = dialog.querySelector('.gallery-viewer-img');
    var captionEl = dialog.querySelector('.gallery-caption');
    var counterEl = dialog.querySelector('.gallery-counter');
    var backBtn   = dialog.querySelector('[data-gallery-back]');

    var thumbs = [];    // thumbnail buttons of the gallery that is open
    var current = 0;    // index of the photo shown in the single-photo view
    var savedScroll = 0;

    function isOpen()  { return dialog.hasAttribute('open'); }
    function viewing() { return !viewer.hidden; }

    /* ── Open / close the pop-up ────────────────────────────────────────── */
    function openDialog() {
        document.documentElement.classList.add('gallery-open');
        if (native) {
            dialog.showModal();
        } else {
            dialog.classList.add('gallery-fallback');
            dialog.setAttribute('open', '');
        }
    }

    function afterClose() {
        document.documentElement.classList.remove('gallery-open');
        viewImg.removeAttribute('src');
    }

    function closeDialog() {
        if (native) { dialog.close(); }
        else { dialog.removeAttribute('open'); afterClose(); }
    }

    function openGallery(key) {
        var active = null;
        for (var i = 0; i < sets.length; i++) {
            var match = sets[i].getAttribute('data-gallery-set') === key;
            sets[i].hidden = !match;
            if (match) active = sets[i];
        }
        if (!active) return;

        thumbs = Array.prototype.slice.call(active.querySelectorAll('.gallery-thumb'));
        titleEl.textContent = active.getAttribute('data-title');
        metaEl.textContent = thumbs.length === 0 ? 'No photos yet'
            : thumbs.length + (thumbs.length === 1 ? ' photo' : ' photos');

        viewer.hidden = true;
        bodyEl.hidden = false;
        bodyEl.scrollTop = 0;

        openDialog();
        titleEl.focus();   // announces the title; avoids a stray focus ring on the close button
    }

    /* ── Single-photo view ──────────────────────────────────────────────── */
    function showPhoto(i) {
        if (!thumbs.length) return;
        current = (i + thumbs.length) % thumbs.length;
        var t = thumbs[current];

        viewImg.classList.add('is-loading');
        viewImg.onload = viewImg.onerror = function () { viewImg.classList.remove('is-loading'); };
        viewImg.src = t.getAttribute('data-full');
        viewImg.alt = t.getAttribute('data-caption');

        captionEl.textContent = t.getAttribute('data-caption');
        counterEl.textContent = (current + 1) + ' / ' + thumbs.length;

        // Warm up the neighbours so next/previous feels instant.
        [1, -1].forEach(function (step) {
            var n = thumbs[(current + step + thumbs.length) % thumbs.length];
            if (n) new Image().src = n.getAttribute('data-full');
        });
    }

    function openViewer(i) {
        savedScroll = bodyEl.scrollTop;
        bodyEl.hidden = true;
        viewer.hidden = false;
        showPhoto(i);
        backBtn.focus();
    }

    function closeViewer() {
        viewer.hidden = true;
        bodyEl.hidden = false;
        bodyEl.scrollTop = savedScroll;
        if (thumbs[current]) thumbs[current].focus();
    }

    /* ── Clicks ─────────────────────────────────────────────────────────── */
    document.addEventListener('click', function (e) {
        var opener = e.target.closest ? e.target.closest('[data-gallery-open]') : null;
        if (opener && !dialog.contains(e.target)) {      // sample-work card or its button
            e.preventDefault();
            openGallery(opener.getAttribute('data-gallery-open'));
            return;
        }
        if (!native && isOpen() && !dialog.contains(e.target)) closeDialog();   // outside click (fallback)
    });

    dialog.addEventListener('click', function (e) {
        if (e.target === dialog) { closeDialog(); return; }          // dark backdrop (native dialog)

        var thumb = e.target.closest('.gallery-thumb');
        if (thumb) { openViewer(thumbs.indexOf(thumb)); return; }

        if (e.target.closest('[data-gallery-close]')) closeDialog();
        else if (e.target.closest('[data-gallery-back]')) closeViewer();
        else if (e.target.closest('[data-gallery-prev]')) showPhoto(current - 1);
        else if (e.target.closest('[data-gallery-next]')) showPhoto(current + 1);
    });

    /* ── Keyboard: ← → to browse, Esc steps back before closing ─────────── */
    document.addEventListener('keydown', function (e) {
        if (!isOpen()) return;
        if (viewing()) {
            if (e.key === 'ArrowLeft')  { e.preventDefault(); showPhoto(current - 1); return; }
            if (e.key === 'ArrowRight') { e.preventDefault(); showPhoto(current + 1); return; }
            if (e.key === 'Escape')     { e.preventDefault(); closeViewer(); return; }
        }
        if (e.key === 'Escape' && !native) closeDialog();
    });

    dialog.addEventListener('cancel', function (e) {          // native Esc
        if (viewing()) { e.preventDefault(); closeViewer(); }
    });
    dialog.addEventListener('close', afterClose);

    /* ── Swipe left/right on touch screens ──────────────────────────────── */
    var startX = null, startY = null;
    stage.addEventListener('touchstart', function (e) {
        startX = e.touches[0].clientX;
        startY = e.touches[0].clientY;
    }, { passive: true });

    stage.addEventListener('touchend', function (e) {
        if (startX === null) return;
        var dx = e.changedTouches[0].clientX - startX;
        var dy = e.changedTouches[0].clientY - startY;
        startX = startY = null;
        if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
            showPhoto(current + (dx < 0 ? 1 : -1));
        }
    }, { passive: true });
})();
</script>
<?php
}

/** Print the gallery styles. Call once inside <head>. */
function rewind_gallery_styles()
{
    ?>
<style>
/* ═══════════════════════════════════════════════════════════════════════════
   gallery_v1.css — "Our Sample Works" photo galleries
   Used by index.php and dashboard.php (with gallery_v1.js + gallery_helpers.php).
   Matches the site's monochrome look: white surfaces, 1px black borders,
   Poppins headings, Inter body text.
═══════════════════════════════════════════════════════════════════════════ */

/* ── Sample-work cards: clickable + "View gallery" button ───────────────── */
.portfolio-item[data-gallery-open] {
    cursor: pointer;
}

.portfolio-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 16px;
    margin-top: 24px;
}

.portfolio-view-btn {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 11px 24px;
    border-radius: 30px;
    background: #000000;
    color: #ffffff;
    border: 1px solid #000000;
    font: 600 0.9rem/1.2 'Inter', sans-serif;
    letter-spacing: 0.02em;
    cursor: pointer;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15);
    transition: transform 0.28s ease, box-shadow 0.28s ease;
}

.portfolio-view-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25);
}

.portfolio-count {
    font-size: 0.85rem;
    color: #2b2b2b;
}

@media (max-width: 1024px) {
    .portfolio-actions { justify-content: center; }
}

/* ── Page scroll lock while the gallery is open ─────────────────────────── */
html.gallery-open { overflow: hidden; }

/* ── Dialog ─────────────────────────────────────────────────────────────── */
.gallery-dialog {
    width: min(1100px, calc(100vw - 32px));
    height: min(820px, calc(100vh - 32px));
    height: min(820px, calc(100dvh - 32px));
    max-width: none;
    max-height: none;
    /* The site's global "* { margin: 0 }" reset removes a dialog's default
       auto margins, which is what centers it — put them back. */
    inset: 0;
    margin: auto;
    padding: 0;
    border: 1px solid #000000;
    border-radius: var(--radius-lg, 24px);
    background: #ffffff;
    color: #000000;
    overflow: hidden;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
}

.gallery-dialog::backdrop {
    background: rgba(10, 10, 10, 0.62);
    -webkit-backdrop-filter: blur(6px);
    backdrop-filter: blur(6px);
}

.gallery-dialog[open] {
    animation: galleryIn 0.26s cubic-bezier(0.16, 1, 0.3, 1);
}

.gallery-dialog [hidden] { display: none !important; }

/* Older browsers that don't know <dialog>: keep it hidden until opened, then
   float it above the page with a dark surround. */
.gallery-dialog:not([open]) { display: none; }

.gallery-dialog.gallery-fallback[open] {
    display: block;
    position: fixed;
    top: 0; right: 0; bottom: 0; left: 0;
    z-index: 99999;
    margin: auto;
    box-shadow: 0 0 0 100vmax rgba(10, 10, 10, 0.62);
}

/* Shown when a gallery folder has no photos yet */
.gallery-empty {
    column-span: all;
    padding: 56px 16px;
    text-align: center;
    font-size: 1rem;
    color: #55555a;
}

@keyframes galleryIn {
    from { opacity: 0; transform: translateY(14px) scale(0.985); }
    to   { opacity: 1; transform: none; }
}

.gallery-shell {
    display: flex;
    flex-direction: column;
    height: 100%;
}

/* ── Header ─────────────────────────────────────────────────────────────── */
.gallery-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 20px 26px;
    border-bottom: 1px solid rgba(0, 0, 0, 0.14);
}

.gallery-title {
    font-family: 'Poppins', sans-serif;
    font-size: 1.4rem;
    font-weight: 700;
    line-height: 1.25;
    color: #000000;
}

.gallery-title:focus,
.gallery-title:focus-visible {
    outline: none;
    box-shadow: none;
    border-radius: 0;
}

.gallery-meta {
    margin-top: 2px;
    font-size: 0.85rem;
    color: #55555a;
}

.gallery-close,
.gallery-nav {
    display: grid;
    place-items: center;
    flex-shrink: 0;
    border-radius: 50%;
    background: #ffffff;
    color: #000000;
    border: 1px solid #000000;
    cursor: pointer;
    transition: background 0.2s ease, color 0.2s ease;
}

.gallery-close { width: 42px; height: 42px; font-size: 1.05rem; }
.gallery-close:hover,
.gallery-nav:hover { background: #000000; color: #ffffff; }

.gallery-close:focus-visible,
.gallery-nav:focus-visible,
.gallery-back:focus-visible,
.gallery-thumb:focus-visible {
    outline: 2px solid #000000;
    outline-offset: 3px;
}

/* ── Grid view (masonry: photos keep their natural shape) ───────────────── */
.gallery-body {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 22px 26px 28px;
    overscroll-behavior: contain;
}

.gallery-grid {
    column-count: 3;
    column-gap: 16px;
}

.gallery-thumb {
    display: block;
    width: 100%;
    margin: 0 0 16px;
    padding: 0;
    break-inside: avoid;
    overflow: hidden;
    border: 1px solid #000000;
    border-radius: var(--radius-md, 16px);
    background: #efefef;
    cursor: zoom-in;
}

.gallery-thumb img {
    width: 100%;
    height: auto;
    transition: transform 0.5s cubic-bezier(0.16, 1, 0.3, 1);
}

.gallery-thumb:hover img { transform: scale(1.04); }

@media (max-width: 860px) {
    .gallery-grid { column-count: 2; }
}

/* ── Single-photo view ──────────────────────────────────────────────────── */
.gallery-viewer {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
}

.gallery-stage {
    position: relative;
    flex: 1;
    min-height: 0;
    background: #0a0a0a;
    touch-action: pan-y;
}

.gallery-viewer-img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    max-width: none;
    object-fit: contain;
    transition: opacity 0.2s ease;
}

.gallery-viewer-img.is-loading { opacity: 0.35; }

.gallery-nav {
    position: absolute;
    top: 50%;
    width: 46px;
    height: 46px;
    margin-top: -23px;
}

.gallery-nav--prev { left: 16px; }
.gallery-nav--next { right: 16px; }

.gallery-bar {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 14px 26px;
    border-top: 1px solid rgba(0, 0, 0, 0.14);
}

.gallery-back {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    padding: 9px 18px;
    border-radius: 30px;
    background: #ffffff;
    color: #000000;
    border: 1.5px solid #000000;
    font: 600 0.85rem/1.2 'Inter', sans-serif;
    cursor: pointer;
    transition: background 0.2s ease, color 0.2s ease;
}

.gallery-back:hover { background: #000000; color: #ffffff; }

.gallery-caption {
    flex: 1;
    min-width: 0;
    font-size: 0.95rem;
    color: #000000;
}

.gallery-counter {
    flex-shrink: 0;
    font-size: 0.85rem;
    color: #55555a;
    font-variant-numeric: tabular-nums;
}

/* ── Phones: fill the screen ────────────────────────────────────────────── */
@media (max-width: 640px) {
    .gallery-dialog {
        width: 100vw;
        height: 100vh;
        height: 100dvh;
        border: 0;
        border-radius: 0;
    }
    .gallery-head { padding: 14px 16px; }
    .gallery-title { font-size: 1.15rem; }
    .gallery-body { padding: 16px 16px 22px; }
    .gallery-grid { column-gap: 12px; }
    .gallery-thumb { margin-bottom: 12px; }
    .gallery-bar { padding: 12px 16px; gap: 10px; flex-wrap: wrap; }
    .gallery-caption { order: 3; flex-basis: 100%; }
    .gallery-counter { margin-left: auto; }
    .gallery-nav { width: 40px; height: 40px; margin-top: -20px; }
    .gallery-nav--prev { left: 10px; }
    .gallery-nav--next { right: 10px; }
}

@media (prefers-reduced-motion: reduce) {
    .gallery-dialog[open] { animation: none; }
    .gallery-thumb img,
    .gallery-viewer-img,
    .portfolio-view-btn { transition: none; }
    .gallery-thumb:hover img { transform: none; }
}
</style>
<?php
}
