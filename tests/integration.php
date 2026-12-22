<?php
// Runs against a released copy of the site. Started by tests/integration.sh.
[, $app, $url] = $argv;
require __DIR__ . '/lib.php';
require "$app/db.php";
require "$app/downpayment_helpers.php";
require "$app/reschedule_helpers.php";

function get(string $path, string $cookie = ''): array
{
    global $url;
    $c = curl_init("$url/$path");
    $headers = [];
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIE => $cookie,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($k))] = trim($v);
            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($c);
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, $headers];
}

$book = function (array $row) use ($conn): int {
    $row += ['user_id' => 1, 'service_name' => 'Gold Package', 'category' => 'event', 'location' => 'Test',
             'event_date' => date('Y-m-d', strtotime('+30 days')), 'event_time' => '2:00 PM', 'status' => 'Pending'];
    $cols = implode(',', array_keys($row));
    $conn->execute_query("INSERT INTO bookings ($cols) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ')', array_values($row));
    return $conn->insert_id;
};
$status = fn(int $id) => $conn->execute_query('SELECT status FROM bookings WHERE id = ?', [$id])->fetch_row()[0];

$conn->query("INSERT INTO users (id, full_name, email) VALUES (1, 'Test Client', 'client@example.test')");

foreach (['index.php', 'services.php', 'login.php', 'contact.php', 'admin_login.php'] as $page) {
    test("$page loads without PHP errors", function () use ($page) {
        [$code, $body, $headers] = get($page);
        same(200, $code, 'status');
        same(0, preg_match('/(Fatal error|Warning|Notice|Deprecated)<\/b>:|Uncaught /', $body), 'PHP errors in page');
        same(true, str_contains($body, '</html>'), 'page is complete');
        same('DENY', $headers['x-frame-options'] ?? null, 'X-Frame-Options');
    });
}
test('services page seeds and lists the packages', function () {
    same(true, str_contains(get('services.php')[1], 'Platinum Package'), 'Platinum Package listed');
});
test('private pages send visitors to a login page', function () {
    foreach (['admin_dashboard.php' => 'admin_login.php', 'book.php' => 'login.php'] as $page => $login) {
        [$code, , $headers] = get($page);
        same(302, $code, "$page status");
        same($login, basename(parse_url($headers['location'] ?? '', PHP_URL_PATH) ?? ''), "$page redirect");
    }
});
test('unpaid bookings are cancelled after 7 days, and only those', function () use ($conn, $book, $status) {
    $ago = fn(int $d) => $conn->query("SELECT NOW() - INTERVAL $d DAY")->fetch_row()[0];
    $late     = $book(['status' => 'Approved', 'approved_at' => $ago(8)]);
    $inTime   = $book(['status' => 'Approved', 'approved_at' => $ago(6)]);
    $awaiting = $book(['status' => 'Approved', 'approved_at' => $ago(8), 'payment_status' => 'Pending Verification']);
    same(1, expire_overdue_downpayments($conn), 'cancelled count');
    same(['Cancelled', 'Approved', 'Approved'], [$status($late), $status($inTime), $status($awaiting)]);
    $conn->query('DELETE FROM bookings');
});
test('an event cannot be moved to a day that already has one', function () use ($conn, $book) {
    $taken = date('Y-m-d', strtotime('+40 days'));
    $free  = date('Y-m-d', strtotime('+41 days'));
    $book(['event_date' => $taken]);
    $id = $book([]);
    same(false, reschedule_booking($conn, $id, $taken, '10:00', 'Family emergency', 'Tester')['ok'], 'taken day');
    same(true, reschedule_booking($conn, $id, $free, '10:00', 'Family emergency', 'Tester')['ok'], 'free day');
    same($free, $conn->query("SELECT event_date FROM bookings WHERE id = $id")->fetch_row()[0], 'saved date');
});

// Signs in with Google and returns [where it ends up, session cookie].
$google = function (string $code, ?string $state = null): array {
    [$status, , $headers] = get('google_auth.php?action=login');
    same(302, $status, 'login redirects to Google');
    $cookie = strtok($headers['set-cookie'], ';');
    parse_str(parse_url($headers['location'], PHP_URL_QUERY), $sent);
    same($GLOBALS['url'] . '/google_auth.php', $sent['redirect_uri'], 'redirect_uri');

    // The session cookie is SameSite=Strict, so browsers leave it out here.
    $back = 'google_auth.php?' . http_build_query(['state' => $state ?? $sent['state'], 'code' => $code]);
    [$status, $body, $headers] = get($back);
    same(200, $status, 'return from Google');
    same(false, isset($headers['set-cookie']), 'the return replaces the session');
    same(1, preg_match('/url=([^"]+)"/', $body, $m), 'the return page continues by itself');

    [, , $headers] = get(html_entity_decode($m[1]), $cookie);
    return [$headers['location'] ?? null, isset($headers['set-cookie']) ? strtok($headers['set-cookie'], ';') : $cookie];
};
test('Google login creates an account and signs in', function () use ($conn, $google) {
    [$to, $cookie] = $google('new');
    same('index.php', $to);
    $user = $conn->query("SELECT id, full_name, email, password FROM users WHERE google_id = 'g-new'")->fetch_assoc();
    same(["Ana O'Brien", 'new.person@example.test', null], [$user['full_name'], $user['email'], $user['password']]);
    [$code, $body] = get('dashboard.php', $cookie);
    same(200, $code, 'dashboard status');
    same(true, str_contains($body, 'Ana O&#039;Brien'), 'name shown correctly');
    same('index.php', $google('new')[0], 'second login');
    same('1', (string) $conn->query("SELECT COUNT(*) FROM users WHERE google_id = 'g-new'")->fetch_row()[0], 'accounts');
});
test('Google login uses the existing account with that email', function () use ($conn, $google) {
    same('index.php', $google('client')[0]);
    same('g-client', $conn->query('SELECT google_id FROM users WHERE id = 1')->fetch_row()[0]);
});
test('Google login refuses a wrong state, a bad code and an unverified email', function () use ($conn, $google) {
    same('login.php', $google('new', 'forged')[0], 'wrong state');
    same('login.php', $google('nonsense')[0], 'bad code');
    same('login.php', $google('unverified')[0], 'unverified email');
    same(0, $conn->query("SELECT id FROM users WHERE email = 'bad@example.test'")->num_rows, 'no account made');
});
