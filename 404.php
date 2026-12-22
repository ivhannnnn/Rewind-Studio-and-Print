<?php
/**
 * 404.php — branded "page not found" page.
 *
 * Wired up in .htaccess with `ErrorDocument 404 /404.php`, so missing URLs
 * show this page (with a real 404 status) instead of the host's default
 * error page. Deliberately standalone: no session, no database, so it can't
 * fail on its own.
 */
require_once __DIR__ . '/security_headers.php';

http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');

// Asset base: the folder 404.php is served from ("/" in production), so the
// stylesheet and logo still load when the missing URL is in a sub-folder.
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/404.php')), '/') . '/';
$b = htmlspecialchars($base, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Page not found — Rewind Studio and Prints</title>
    <link rel="icon" type="image/jpeg" href="<?= $b ?>logo.jpg">
    <link rel="stylesheet" href="<?= $b ?>theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <style>
        body {
            min-height: 100vh;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            box-sizing: border-box;
            background: var(--paper, #fff);
            color: var(--text-primary, #0a0a0a);
            font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
        }
        .nf-card {
            max-width: 460px;
            width: 100%;
            text-align: center;
            border: 2px solid var(--border, #000);
            border-radius: 18px;
            padding: 40px 28px;
            background: var(--surface, #fff);
        }
        .nf-logo {
            width: 84px;
            height: 84px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--border, #000);
        }
        .nf-code {
            font-family: 'Poppins', sans-serif;
            font-size: 64px;
            font-weight: 800;
            line-height: 1;
            margin: 20px 0 8px;
            letter-spacing: -2px;
        }
        .nf-title {
            font-family: 'Poppins', sans-serif;
            font-size: 20px;
            font-weight: 700;
            margin: 0 0 10px;
        }
        .nf-text {
            color: var(--text-tertiary, #55555a);
            margin: 0 0 28px;
            line-height: 1.55;
        }
        .nf-actions {
            display: flex;
            gap: 10px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .nf-btn {
            display: inline-block;
            padding: 11px 20px;
            border-radius: 999px;
            border: 2px solid var(--ink, #0a0a0a);
            font-weight: 600;
            text-decoration: none;
            color: var(--ink, #0a0a0a);
            background: transparent;
        }
        .nf-btn.primary {
            background: var(--ink, #0a0a0a);
            color: var(--paper, #fff);
        }
        .nf-btn:hover { opacity: .85; }
    </style>
</head>
<body>
    <main class="nf-card">
        <img class="nf-logo" src="<?= $b ?>logo.jpg" alt="Rewind Studio and Prints logo">
        <div class="nf-code">404</div>
        <h1 class="nf-title">This page doesn't exist</h1>
        <p class="nf-text">The link may be broken or the page may have moved.
            Head back home or browse our services.</p>
        <div class="nf-actions">
            <a class="nf-btn primary" href="<?= $b ?>index.php">Back to home</a>
            <a class="nf-btn" href="<?= $b ?>services.php">Our services</a>
            <a class="nf-btn" href="<?= $b ?>contact.php">Contact us</a>
        </div>
    </main>
</body>
</html>
