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

// A browser with its own cookies: $b('page.php') or $b('page.php', [fields]).
// Fields get the page's own CSRF token from $form when it is given.
function browser(): Closure
{
    $c = curl_init();
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEFILE => '']);
    $send = function (string $path, ?array $fields = null) use ($c): array {
        curl_setopt($c, CURLOPT_URL, $GLOBALS['url'] . "/$path");
        $fields === null
            ? curl_setopt($c, CURLOPT_HTTPGET, true)
            : curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields]);
        $body = (string) curl_exec($c);
        return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, basename((string) curl_getinfo($c, CURLINFO_REDIRECT_URL))];
    };
    return function (string $path, ?array $fields = null, ?string $form = null) use ($send): array {
        if ($form !== null) {
            same(1, preg_match('/name="csrf_token"\s+value="(\w+)"/', $send($form)[1], $m), "form on $form");
            $fields['csrf_token'] = $m[1];
        }
        return $send($path, $fields);
    };
}
$hash = password_hash('Correct1pw', PASSWORD_BCRYPT, ['cost' => 4]);
$conn->execute_query("INSERT INTO users (id, username, full_name, email, password) VALUES (50, 'member', 'Member', 'member@example.test', ?)", [$hash]);
$conn->execute_query("INSERT INTO admins (full_name, username, password) VALUES ('Boss', 'boss', ?)", [$hash]);
$guest = fn(Closure $b) => $b('guest_login.php', ['guest_name' => 'Gina Guest', 'guest_email' => 'gina@example.test'], 'login.php');

test('a guest account opens again only in the browser that made it', function () use ($guest) {
    $own = browser();
    same('index.php', $guest($own)[2], 'first visit');
    same(200, $own('profile.php')[0], 'guest is signed in');
    same('index.php', $guest($own)[2], 'same browser');

    $stranger = browser();
    same('login.php', $guest($stranger)[2], 'another browser');
    same('login.php', $stranger('profile.php')[2], 'stranger stays signed out');

    $own('logout.php');
    same('login.php', $guest($own)[2], 'after logging out, for shared computers');
});
test('a password reset link works once, and says nothing about who has an account', function () use ($conn) {
    $ask = fn(string $email) => browser()('send_code.php', ['email' => $email], 'forgot_password.php');
    same([302, 'forgot_password.php'], [$ask('nobody@example.test')[0], $ask('nobody@example.test')[2]], 'unknown email');
    same([302, 'forgot_password.php'], [($r = $ask('member@example.test'))[0], $r[2]], 'known email');
    $token = $conn->query('SELECT token FROM forgot_password WHERE user_id = 50')->fetch_row()[0];
    $link = "reset_password.php?token=$token";
    $b = browser();
    same(true, str_contains($b($link)[1], 'name="password2"'), 'the link shows the form');
    same(true, str_contains($b($link, ['password' => 'Changed1pw', 'password2' => 'Changed1pw'])[1], 'reset successfully'), 'reset');
    same(true, str_contains($b($link)[1], 'already used'), 'second use');
    same('dashboard.php', $b('logins.php', ['username' => 'member', 'password' => 'Changed1pw'])[2], 'new password');
});
test('password guessing is stopped even with new cookies each time', function () use ($conn) {
    $customer = fn(string $pw, string $name = 'member') => browser()('logins.php', ['username' => $name, 'password' => $pw])[2];
    $admin = fn(string $pw) => browser()('admin_login.php', ['login' => 1, 'username' => 'boss', 'password' => $pw], 'admin_login.php')[2];
    for ($i = 0; $i < 5; $i++) {
        $customer('wrong', $i % 2 ? 'member' : 'member@example.test');
        $admin('wrong');
    }
    same('login.php', $customer('Changed1pw'), 'customer is blocked');
    same('', $admin('Correct1pw'), 'admin is blocked');
    $conn->query('UPDATE login_attempts SET created_at = created_at - INTERVAL 16 MINUTE');
    same('dashboard.php', $customer('Changed1pw'), 'customer after 15 minutes');
    same('admin_dashboard.php', $admin('Correct1pw'), 'admin after 15 minutes');
});
test('receipts open only for their customer and the admin', function () use ($conn, $book) {
    $id = $book(['user_id' => 50, 'status' => 'Approved', 'approved_at' => date('Y-m-d H:i:s'), 'package_price' => 1000, 'down_payment' => 300]);
    $png = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $owner = browser();
    $owner('logins.php', ['username' => 'member', 'password' => 'Changed1pw']);
    $sent = $owner('submit_payment.php', ['booking_id' => $id, 'amount' => 300, 'reference_number' => 'ABC12345',
        'receipt_image' => new CURLFile($png, 'image/png', 'r.png')], "payment.php?booking_id=$id");
    same("success.php?booking_id=$id", $sent[2], 'upload');
    $file = $conn->query("SELECT receipt_image FROM bookings WHERE id = $id")->fetch_row()[0];
    same(1, preg_match("~^uploads/receipts/receipt_{$id}_\\d+_[0-9a-f]{16}\\.png$~", $file), 'the file name cannot be guessed');

    $link = "receipt.php?booking_id=$id&type=payment";
    same([200, file_get_contents($png)], array_slice($owner($link), 0, 2), 'customer');
    $admin = browser();
    $admin('admin_login.php', ['login' => 1, 'username' => 'boss', 'password' => 'Correct1pw'], 'admin_login.php');
    same(200, $admin($link)[0], 'admin');
    same(true, str_contains($admin('admin_payments.php')[1], "receipt.php?booking_id=$id&amp;type=payment"), 'admin page uses the link');
    same(404, browser()($link)[0], 'visitor');
    $other = browser();
    $other('guest_login.php', ['guest_name' => 'Otto Other', 'guest_email' => 'otto@example.test'], 'login.php');
    same(404, $other($link)[0], 'another customer');
});
test('only a completed booking can be reviewed', function () use ($conn, $book) {
    $b = browser();
    $b('logins.php', ['username' => 'member', 'password' => 'Changed1pw']);
    $open = $book(['user_id' => 50, 'status' => 'Approved']);
    $done = $book(['user_id' => 50, 'status' => 'Completed']);
    same('booking_status.php', $b("rate.php?booking_id=$open")[2], 'form for an open booking');
    $review = ['submit_review' => 1, 'rating' => 5, 'feedback' => 'Lovely photos, thank you'];
    $b("rate.php?booking_id=$open", $review, "rate.php?booking_id=$done");
    same('booking_status.php?reviewed=1', $b("rate.php?booking_id=$done", $review, "rate.php?booking_id=$done")[2], 'completed booking');
    same([[(string) $done]], array_map(fn($r) => [(string) $r[0]], $conn->query('SELECT booking_id FROM reviews')->fetch_all()), 'reviews saved');
});
test('library example pages are gone', function () {
    same([404, 404], [get('PHPMailer/get_oauth_token.php')[0], get('phpqrcode/index.php')[0]]);
});
