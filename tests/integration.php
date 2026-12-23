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
    $send = function (string $path, array|string|null $fields = null) use ($c): array {
        curl_setopt($c, CURLOPT_URL, $GLOBALS['url'] . "/$path");
        $fields === null
            ? curl_setopt($c, CURLOPT_HTTPGET, true)
            : curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields]);
        $body = (string) curl_exec($c);
        return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, basename((string) curl_getinfo($c, CURLINFO_REDIRECT_URL))];
    };
    return function (string $path, array|string|null $fields = null, ?string $form = null) use ($send): array {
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
test('library example pages are gone', function () use ($app) {
    same([false, false], [is_file("$app/PHPMailer/get_oauth_token.php"), is_dir("$app/phpqrcode")]);
});

// ── Loopholes closed in December 2026 ──────────────────────────────────────
$member = function (int $id, string $name) use ($conn, $hash): Closure {
    $conn->execute_query('INSERT INTO users (id, username, full_name, email, password) VALUES (?, ?, ?, ?, ?)',
        [$id, $name, ucfirst($name), "$name@example.test", $hash]);
    return function () use ($name) {
        $b = browser();
        same('dashboard.php', $b('logins.php', ['username' => $name, 'password' => 'Correct1pw'])[2], "$name logs in");
        return $b;
    };
};
test('Google login takes an account back from whoever signed up with that email', function () use ($conn, $google) {
    $conn->query("DELETE FROM users WHERE google_id = 'g-new'");
    $stranger = browser();
    $stranger('signup.php', ['username' => 'stranger', 'full_name' => 'S', 'email' => 'new.person@example.test', 'password' => 'Stranger1pw'], 'login.php');
    same('dashboard.php', $stranger('logins.php', ['username' => 'stranger', 'password' => 'Stranger1pw'])[2], 'stranger is in');
    [$to, $cookie] = $google('new');
    same(['index.php', 200], [$to, get('profile.php', $cookie)[0]], 'the owner is in');
    same('login.php', $stranger('profile.php')[2], 'stranger is logged out');
    same('login.php', $stranger('logins.php', ['username' => 'stranger', 'password' => 'Stranger1pw'])[2], 'old password');
});
test('changing the email removes the Google link, and needs a password', function () use ($conn, $member) {
    $b = $member(60, 'linked')();
    $conn->query("UPDATE users SET google_id = 'g-60' WHERE id = 60");
    same('login.php', $b('profile.php')[2], 'a new Google link logs older logins out');
    $b('logins.php', ['username' => 'linked', 'password' => 'Correct1pw']);
    $save = ['update_profile' => 1, 'full_name' => 'Linked', 'username' => 'linked', 'email' => 'other@example.test'];
    $b('profile.php', $save, 'profile.php');
    same('linked@example.test', $conn->query('SELECT email FROM users WHERE id = 60')->fetch_row()[0], 'without the password');
    $b('profile.php', $save + ['current_password' => 'Correct1pw'], 'profile.php');
    same(['other@example.test', null], $conn->query('SELECT email, google_id FROM users WHERE id = 60')->fetch_row(), 'saved');
    same(200, $b('profile.php')[0], 'still logged in');
});
test('a new password logs out every other browser', function () use ($conn, $member) {
    $login = $member(61, 'pat');
    [$own, $other] = [$login(), $login()];
    $own('profile.php', ['change_password' => 1, 'current_password' => 'Correct1pw', 'new_password' => 'Second1pw', 'confirm_password' => 'Second1pw'], 'profile.php');
    same([200, 'login.php'], [$own('profile.php')[0], $other('profile.php')[2]], 'after a change');
    $token = str_repeat('ab', 16);
    $conn->execute_query('INSERT INTO forgot_password (user_id, token, expires_at) VALUES (61, ?, ?)', [$token, date('Y-m-d H:i:s', time() + 600)]);
    browser()("reset_password.php?token=$token", ['password' => 'Third1pw', 'password2' => 'Third1pw']);
    same('login.php', $own('profile.php')[2], 'after a reset');
});
test('archived accounts are logged out and cannot log in', function () use ($conn, $member) {
    $b = $member(62, 'archie')();
    $conn->query('UPDATE users SET is_archived = 1 WHERE id = 62');
    same('login.php', $b('dashboard.php')[2], 'open login');
    same('login.php', $b('logins.php', ['username' => 'archie', 'password' => 'Correct1pw'])[2], 'new login');
    $conn->query('UPDATE users SET is_archived = 0 WHERE id = 62');
    same('dashboard.php', $b('logins.php', ['username' => 'archie', 'password' => 'Correct1pw'])[2], 'after restoring');
});
test("a username cannot be another person's email", function () use ($conn, $member) {
    $mal = $member(63, 'mal')();
    $victim = $member(64, 'vic');
    $mal('profile.php', ['update_profile' => 1, 'full_name' => 'Mal', 'username' => 'vic@example.test', 'email' => 'mal@example.test'], 'profile.php');
    same('mal', $conn->query('SELECT username FROM users WHERE id = 63')->fetch_row()[0], 'username');
    $conn->query("UPDATE users SET username = 'vic@example.test' WHERE id = 63");   // one saved before the rule
    $b = browser();
    $b('logins.php', ['username' => 'vic@example.test', 'password' => 'Correct1pw']);
    same(true, str_contains($b('profile.php')[1], 'value="vic@example.test"') && !str_contains($b('profile.php')[1], 'mal@example.test'), 'the email opens its owner\'s account');
});
test('bookings need a real date from today to 2 years ahead', function () use ($conn, $member) {
    $conn->query('DELETE FROM bookings');
    $b = $member(65, 'dates')();
    $try = function (string $date) use ($b, $conn): int {
        $conn->query('DELETE FROM bookings');
        $b('process_booking.php', ['agree_nonrefundable' => 1, 'service_name' => 'Gold Package', 'event_date' => $date, 'event_time' => '2:00 PM', 'phone' => '09171234567',
            'location' => 'L', 'client_address' => 'A', 'event_type' => 'E', 'church' => 'C', 'reception' => 'R'], 'book.php?service=Gold%20Package');
        return $conn->query('SELECT id FROM bookings')->num_rows;
    };
    same(1, $try(date('Y-m-d', strtotime('+1 year'))), 'next year');
    foreach (['2020-01-01', date('Y') . '-1-01', date('Y') . '-9-9', '2027-02-31', '9000-01-01', 'zzz', ''] as $date) {
        same(0, $try($date), "date '$date'");
    }
});
test('one payment takes one receipt until it is rejected', function () use ($conn, $book, $member, $app) {
    $b = $member(66, 'payer')();
    $id = $book(['user_id' => 66, 'status' => 'Approved', 'approved_at' => date('Y-m-d H:i:s'), 'package_price' => 1000, 'down_payment' => 300]);
    $png = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $send = fn() => $b('submit_payment.php', ['booking_id' => $id, 'amount' => 300, 'reference_number' => 'PAYER12345',
        'receipt_image' => new CURLFile($png, 'image/png', 'r.png')], 'booking_status.php')[2];
    $files = fn() => count(glob("$app/uploads/receipts/receipt_{$id}_*"));
    same(["success.php?booking_id=$id", '', 1], [$send(), $send(), $files()], 'second receipt is refused');
    $conn->query("UPDATE bookings SET payment_status = 'Unpaid' WHERE id = $id");
    same("success.php?booking_id=$id", $send(), 'after a rejection');
});
test('contact messages and invite codes are limited even with new cookies', function () use ($conn) {
    $conn->query('DELETE FROM contact_messages');
    for ($i = 0; $i < 12; $i++) {
        browser()('contact.php', ['name' => 'N', 'email' => 'n@example.test', 'subject' => 'S', 'message' => 'M'], 'contact.php');
    }
    same(10, $conn->query('SELECT id FROM contact_messages')->num_rows, 'messages saved');
    $code = fn(string $c) => browser()('admin_register.php', ['register' => 1, 'invite_code' => $c, 'full_name' => 'E', 'username' => 'evil',
        'password' => 'Correct1pw', 'confirm_password' => 'Correct1pw'], 'admin_register.php')[1];
    for ($i = 0; $i < 5; $i++) {
        same(true, str_contains($code("guess$i"), 'Invalid invite code'), "guess $i");
    }
    same(true, str_contains($code('test-invite-code'), 'Too many attempts'), 'the right code while blocked');
    $conn->query('UPDATE login_attempts SET created_at = created_at - INTERVAL 16 MINUTE');
    same(true, str_contains($code('test-invite-code'), 'Account created'), 'the right code later');
});
test('messages sent from a shared computer are gone after logout', function () use ($conn, $member) {
    $b = browser();
    $b('contact.php', ['name' => 'N', 'email' => 'n@example.test', 'subject' => 'S', 'message' => 'BEFORE-LOGIN'], 'contact.php');
    same(true, str_contains($b('contact.php')[1], 'BEFORE-LOGIN'), 'a visitor sees their own message');
    $member(67, 'shared');
    $b('logins.php', ['username' => 'shared', 'password' => 'Correct1pw']);
    $b('contact.php', ['name' => 'N', 'email' => 'n@example.test', 'subject' => 'S', 'message' => 'LOGGED-IN'], 'contact.php');
    same(true, str_contains($b('contact.php')[1], 'LOGGED-IN'), 'the customer sees theirs');
    $b('logout.php');
    same(0, preg_match('/BEFORE-LOGIN|LOGGED-IN/', $b('contact.php')[1]), 'after logout');
});

// ── Second round, December 2026 ────────────────────────────────────────────
$boss = function (): Closure {
    $b = browser();
    same('admin_dashboard.php', $b('admin_login.php', ['login' => 1, 'username' => 'boss', 'password' => 'Correct1pw'], 'admin_login.php')[2], 'admin logs in');
    return $b;
};
test('an admin is logged out when the password changes or the account is deleted', function () use ($conn, $boss, $hash) {
    $b = $boss();
    same(200, $b('admin_users.php')[0], 'before');
    $conn->execute_query("UPDATE admins SET password = ? WHERE username = 'boss'", [password_hash('Correct1pw', PASSWORD_DEFAULT)]);
    foreach (['admin_dashboard', 'admin_bookings', 'admin_payments', 'admin_users', 'admin_messages', 'admin_contact_messages', 'admin_services', 'admin_pricing', 'admin_sales_report', 'print_bookings'] as $page) {
        same('admin_login.php', $b("$page.php")[2], "$page.php after a new password");
    }
    $b = $boss();
    $row = $conn->query("SELECT * FROM admins WHERE username = 'boss'")->fetch_assoc();
    $conn->query("DELETE FROM admins WHERE username = 'boss'");
    same('admin_login.php', $b('admin_contact_messages.php')[2], 'after deleting the account');
    $conn->execute_query('INSERT INTO admins (' . implode(',', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?,', count($row)), ',') . ')', array_values($row));
});
test('a cancelled booking never comes back', function () use ($conn, $book, $boss, $status) {
    $b = $boss();
    $id = $book(['status' => 'Cancelled', 'payment_status' => 'Pending Verification', 'package_price' => 1000, 'down_payment' => 300]);
    same(true, str_contains($b('admin_payments.php')[1], 'This booking is cancelled'), 'the admin is told');
    $b('approve_payment.php', ['booking_id' => $id], 'admin_payments.php');
    same(['Cancelled', 'Paid'], $conn->query("SELECT status, payment_status FROM bookings WHERE id = $id")->fetch_row(), 'payment is only recorded');
    $b('reject_payment.php', ['booking_id' => $id, 'reject_reason' => 'x'], 'admin_payments.php');
    same('Paid', $conn->query("SELECT payment_status FROM bookings WHERE id = $id")->fetch_row()[0], 'an approved payment cannot be rejected');
    foreach (['approve', 'confirm', 'finish', 'reject'] as $action) {
        $b('admin_bookings.php', ['id' => $id, 'action' => $action], 'admin_bookings.php');
        same('Cancelled', $status($id), "$action on an old page");
    }
    $id = $book([]);
    foreach (['approve' => 'Approved', 'confirm' => 'Confirmed', 'finish' => 'Completed'] as $action => $to) {
        $b('admin_bookings.php', ['id' => $id, 'action' => $action], 'admin_bookings.php');
        same($to, $status($id), "normal $action");
    }
    $id = $book(['status' => 'Approved', 'payment_status' => 'Pending Verification']);
    $b('approve_payment.php', ['booking_id' => $id], 'admin_payments.php');
    same('Confirmed', $status($id), 'normal payment');
});
test('3 waiting bookings per customer, and a rejected one frees its day', function () use ($conn, $member) {
    $conn->query('DELETE FROM bookings');
    $order = function (Closure $b, int $days) use ($conn): bool {
        $before = $conn->query('SELECT id FROM bookings')->num_rows;
        $b('process_booking.php', ['agree_nonrefundable' => 1, 'service_name' => 'Gold Package', 'event_date' => date('Y-m-d', strtotime("+$days days")), 'event_time' => '2:00 PM',
            'phone' => '09171234567', 'location' => 'L', 'client_address' => 'A', 'event_type' => 'E', 'church' => 'C', 'reception' => 'R'], 'book.php?service=Gold%20Package');
        return $conn->query('SELECT id FROM bookings')->num_rows > $before;
    };
    [$one, $two] = [$member(70, 'onna')(), $member(71, 'twon')()];
    same([true, true, true, false], [$order($one, 40), $order($one, 41), $order($one, 42), $order($one, 43)], 'first customer');
    same(false, $order($two, 40), 'taken day');
    $conn->query("UPDATE bookings SET status = 'Rejected' WHERE user_id = 70 LIMIT 1");
    same(true, $order($two, 40), 'the rejected day');
    same(true, $order($one, 43), 'room for one more');
});
test('5 new accounts per connection, even with new cookies', function () use ($conn) {
    $conn->query('DELETE FROM login_attempts');
    $before = $conn->query('SELECT id FROM users')->num_rows;
    for ($i = 0; $i < 4; $i++) {
        browser()('signup.php', ['username' => "many$i", 'full_name' => 'M', 'email' => "many$i@example.test", 'password' => 'Correct1pw'], 'login.php');
        browser()('guest_login.php', ['guest_name' => 'Many Guests', 'guest_email' => "guest$i@example.test"], 'login.php');
    }
    same(5, $conn->query('SELECT id FROM users')->num_rows - $before, 'accounts made');
    $conn->query('DELETE FROM login_attempts');
});
test('a payment reference works for one payment only', function () use ($conn, $book, $member, $boss) {
    $b = $member(900, 'refer')();
    $row = ['user_id' => 900, 'status' => 'Approved', 'approved_at' => date('Y-m-d H:i:s'), 'package_price' => 1000, 'down_payment' => 300];
    [$first, $second] = [$book($row), $book(['event_date' => date('Y-m-d', strtotime('+31 days'))] + $row)];
    $png = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $pay = fn(string $page, int $id, string $ref) => $b($page, ['booking_id' => $id, 'amount' => 300, 'reference_number' => $ref,
        'receipt_image' => new CURLFile($png, 'image/png', 'r.png')], 'booking_status.php')[2];
    same("success.php?booking_id=$first", $pay('submit_payment.php', $first, 'GCASH777'), 'first use');
    same('', $pay('submit_payment.php', $second, 'gcash777'), 'used for another booking');
    $conn->query("UPDATE bookings SET status = 'Confirmed', payment_status = 'Paid' WHERE id = $first");
    same("pay_balance.php?booking_id=$first", $pay('submit_balance_payment.php', $first, 'GCASH777'), 'used again for the balance');
    same('booking_status.php', $pay('submit_balance_payment.php', $first, 'GCASH778'), 'a new number for the balance');
    $conn->query("UPDATE bookings SET payment_status = 'Pending Verification', reference_number = 'GCASH777' WHERE id = $second");   // one sent before the rule
    same(true, str_contains($boss()('admin_payments.php')[1], 'used more than once'), 'the admin is warned');
});

// ── Third round, December 2026 ─────────────────────────────────────────────
test('a customer with bookings can be archived but not deleted', function () use ($conn, $book, $member, $boss) {
    $member(910, 'keeper');
    $member(911, 'leaver');
    $id = $book(['user_id' => 910, 'status' => 'Confirmed', 'payment_status' => 'Paid']);
    $conn->query('UPDATE users SET is_archived = 1 WHERE id IN (910, 911)');
    $b = $boss();
    $page = $b('admin_users.php?view=archived')[1];
    same([0, 1], [substr_count($page, 'name="delete_id" value="910"'), substr_count($page, 'name="delete_id" value="911"')], 'delete buttons');
    foreach ([910, 911] as $user) {
        $b('admin_users.php', ['view' => 'archived', 'delete_id' => $user], 'admin_users.php?view=archived');
    }
    same([[910]], array_map(fn($r) => [(int) $r[0]], $conn->query('SELECT id FROM users WHERE id IN (910, 911)')->fetch_all()), 'accounts left');
    same(true, str_contains($b('admin_bookings.php')[1], "bk-detail-$id\""), 'the booking is still shown');
});
test('chat limits count every login of the customer', function () use ($conn, $book, $member) {
    $login = $member(912, 'chatty');
    $id = $book(['user_id' => 912]);
    $say = function (Closure $b) use ($id): int {
        preg_match('/CSRF_TOKEN\s*=\s*"(\w+)"/', $b("user_message.php?booking_id=$id")[1], $m);
        return $b('save_message.php', json_encode(['csrf_token' => $m[1] ?? '', 'booking_id' => $id, 'message' => 'Hi']))[0];
    };
    $later = fn(int $s) => $conn->query("UPDATE messages SET created_at = created_at - INTERVAL $s SECOND WHERE user_id = 912");
    same(200, $say($login()), 'first message');
    $conn->query('UPDATE messages SET created_at = NOW() + INTERVAL 5 SECOND WHERE user_id = 912');   // however slow the test is
    same(429, $say($login()), 'another login right away');
    $later(10);
    same(200, $say($login()), 'a little later');
    for ($i = 0; $i < 18; $i++) {
        $conn->query("INSERT INTO messages (user_id, booking_id, message, sender, status, created_at) VALUES (912, $id, 'x', 'user', 'read', NOW() - INTERVAL 5 SECOND)");
    }
    $later(3);
    same(429, $say($login()), 'more than 20 in a minute');
    $later(61);
    same(200, $say($login()), 'a minute later');
});
test('events need a real time', function () use ($conn, $member) {
    $b = $member(913, 'timely')();
    $order = function (string $time) use ($b, $conn): bool {
        $conn->query('DELETE FROM bookings WHERE user_id = 913');
        $b('process_booking.php', ['agree_nonrefundable' => 1, 'service_name' => 'Gold Package', 'event_date' => date('Y-m-d', strtotime('+200 days')), 'event_time' => $time,
            'phone' => '09171234567', 'location' => 'L', 'client_address' => 'A', 'event_type' => 'E', 'church' => 'C', 'reception' => 'R'], 'book.php?service=Gold%20Package');
        return $conn->query('SELECT id FROM bookings WHERE user_id = 913')->num_rows === 1;
    };
    foreach (['14:00', '00:30', '23:59', '2:00 PM', '02:00pm', '12:15 AM'] as $time) {
        same(true, $order($time), $time);
    }
    foreach (['99:99', '24:00', '14:60', '13:00 PM', '0:10 AM', 'noon', '14:00 <b>'] as $time) {
        same(false, $order($time), $time);
    }
});
test('changing the password cancels an old reset link', function () use ($conn, $member) {
    $b = $member(914, 'relinked')();
    $token = str_repeat('ab', 16);
    $conn->execute_query('INSERT INTO forgot_password (user_id, token, expires_at) VALUES (914, ?, ?)', [$token, date('Y-m-d H:i:s', time() + 86400)]);
    $works = fn() => str_contains(browser()("reset_password.php?token=$token")[1], 'name="password2"');
    same(true, $works(), 'before');
    $b('profile.php', ['change_password' => 1, 'current_password' => 'Correct1pw', 'new_password' => 'Another1pw', 'confirm_password' => 'Another1pw'], 'profile.php');
    same(false, $works(), 'after');
});

// ── Fourth round, December 2026 ────────────────────────────────────────────
test('clearing all data needs the word DELETE and no active booking', function () use ($conn, $book, $boss) {
    $conn->query('DELETE FROM bookings');
    $b = $boss();
    // The token comes from another page: the button itself is hidden while a booking is active.
    $clear = function (?string $word) use ($b, $conn): int {
        $b('admin_dashboard.php', ['clear_all' => 1] + ($word === null ? [] : ['confirm_text' => $word]), 'admin_pricing.php');
        return $conn->query('SELECT id FROM bookings')->num_rows;
    };
    foreach ([['Pending', 'Unpaid'], ['Approved', 'Unpaid'], ['Confirmed', 'Paid']] as [$status, $paid]) {
        $conn->query('DELETE FROM bookings');
        $book(['status' => $status, 'payment_status' => $paid]);
        same(1, $clear('DELETE'), "$status / $paid");
        same(false, str_contains($b('admin_dashboard.php')[1], 'name="clear_all"'), 'no button');
    }
    foreach ([['Completed', 'Paid'], ['Cancelled', 'Pending Verification'], ['Rejected', 'Unpaid']] as [$status, $paid]) {
        $conn->query('DELETE FROM bookings');
        $book(['status' => $status, 'payment_status' => $paid]);
        same($paid !== 'Unpaid', str_contains($b('admin_dashboard.php')[1], 'has a payment record'), "$status / $paid: payment warning");
        same([1, 1, 0], [$clear(null), $clear('delete'), $clear('DELETE')], "$status / $paid");
    }
});
test('5 wrong passwords in the profile, however often someone logs in', function () use ($conn, $member) {
    $login = $member(920, 'guessed');
    $change = fn(Closure $b, string $old) => $b('profile.php', ['change_password' => 1, 'current_password' => $old, 'new_password' => 'Another1pw', 'confirm_password' => 'Another1pw'], 'profile.php');
    $works = fn(string $pw) => password_verify($pw, $conn->query('SELECT password FROM users WHERE id = 920')->fetch_row()[0]);
    for ($i = 0; $i < 4; $i++) {
        $change($login(), "guess$i");
    }
    $b = $login();
    $b('profile.php', ['update_profile' => 1, 'full_name' => 'G', 'username' => 'guessed', 'email' => 'other@example.test', 'current_password' => 'guess'], 'profile.php');
    $change($b, 'Correct1pw');
    same(true, str_contains($b('profile.php')[1], 'Too many attempts'), 'the customer is told');
    same(true, $works('Correct1pw'), 'nothing changed');
    $b('profile.php', ['update_profile' => 1, 'full_name' => 'New Name', 'username' => 'guessed', 'email' => 'guessed@example.test'], 'profile.php');
    same('New Name', $conn->query('SELECT full_name FROM users WHERE id = 920')->fetch_row()[0], 'the name can still be changed');
    $conn->query('UPDATE login_attempts SET created_at = created_at - INTERVAL 16 MINUTE');
    $change($b, 'Correct1pw');
    same(true, $works('Another1pw'), 'after 15 minutes');
});
test('too long names and emails get a message, not an error page', function () use ($conn, $member) {
    $conn->query('DELETE FROM login_attempts');
    $b = $member(921, 'lengthy')();
    $long = str_repeat('a', 60) . '@' . str_repeat('b', 60) . '.test';
    $save = fn(string $name, string $email) => $b('profile.php', ['update_profile' => 1, 'full_name' => $name, 'username' => 'lengthy', 'email' => $email, 'current_password' => 'Correct1pw'], 'profile.php');
    same('profile.php', $save(str_repeat('é', 101), 'lengthy@example.test')[2], 'name');
    same(true, str_contains($b('profile.php')[1], 'Full name must be'), 'name message');
    same('profile.php', $save('L', $long)[2], 'email');
    same(true, str_contains($b('profile.php')[1], 'Email must be'), 'email message');
    $save(str_repeat('é', 100), 'lengthy@example.test');
    same(100, mb_strlen($conn->query('SELECT full_name FROM users WHERE id = 921')->fetch_row()[0]), '100 letters fit');
    same('login.php', browser()('signup.php', ['username' => 'longmail', 'full_name' => 'L', 'email' => $long, 'password' => 'Correct1pw'], 'login.php')[2], 'signup');
    same('login.php', browser()('guest_login.php', ['guest_name' => 'Long Mail', 'guest_email' => $long], 'login.php')[2], 'guest');
});
test('studio bookings take at most 50 people', function () use ($conn, $member) {
    $name = $conn->query("SELECT p.name FROM service_packages p JOIN service_sections s ON s.id = p.section_id
        WHERE s.category = 'studio' AND p.booking_form != 'studio_rental' AND p.is_active = 1 LIMIT 1")->fetch_row()[0];
    $b = $member(922, 'crowd')();
    $order = function (string $people) use ($b, $conn, $name): int {
        $conn->query('DELETE FROM bookings WHERE user_id = 922');
        $b('process_booking.php', ['agree_nonrefundable' => 1, 'service_name' => $name, 'event_date' => date('Y-m-d', strtotime('+210 days')), 'event_time' => '1:00-2:00 pm', 'phone' => '09171234567',
            'family_count' => $people, 'shoot_type' => 'S', 'celebrant_name' => 'C', 'celebrant_nickname' => 'N', 'celebrant_birthday' => '2000-01-01', 'theme' => 'T', 'location' => 'L'], 'book.php?service=' . rawurlencode($name));
        return $conn->query('SELECT id FROM bookings WHERE user_id = 922')->num_rows;
    };
    same([1, 1, 0, 0, 0], array_map($order, ['1', '50', '51', '1e3', '999999999999']), 'people');
});
