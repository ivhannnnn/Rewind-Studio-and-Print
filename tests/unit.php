<?php
// Rules that need no database.   php tests/unit.php
require __DIR__ . '/lib.php';
require __DIR__ . '/../balance_helpers.php';
require __DIR__ . '/../downpayment_helpers.php';
require __DIR__ . '/../pricing_helpers.php';
require __DIR__ . '/../env.php';

$day = fn(string $offset) => (new DateTimeImmutable($offset, new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$booking = fn(array $change = []) => $change + [
    'status' => 'Confirmed', 'payment_status' => 'Paid', 'balance_status' => 'Unpaid',
    'package_price' => '10000.00', 'down_payment' => '3000.00', 'event_date' => $day('+5 days'),
];

test('balance is package price minus down payment', function () use ($booking) {
    same(7000.0, booking_balance_due($booking()));
});
test('balance assumes 30% down when none is stored', function () use ($booking) {
    same(7000.0, booking_balance_due($booking(['down_payment' => 0])));
});
test('balance is zero when paid in full, and never negative', function () use ($booking) {
    same(0.0, booking_balance_due($booking(['down_payment' => 10000])));
    same(0.0, booking_balance_due($booking(['down_payment' => 12000])));
});
test('balance can be paid until the day before the event', function () use ($day) {
    same(true, balance_window_open($day('+1 day')));
    same(false, balance_window_open($day('today')));
    same(false, balance_window_open($day('-1 day')));
    same(false, balance_window_open(null));
});
test('balance needs a confirmed booking with a verified down payment', function () use ($booking) {
    same(true, balance_payable($booking()));
    same(false, balance_payable($booking(['status' => 'Pending'])));
    same(false, balance_payable($booking(['payment_status' => 'Pending Verification'])));
    same(false, balance_payable($booking(['balance_status' => 'Paid'])));
    same(false, balance_payable($booking(['down_payment' => 10000])));
});
test('down payment deadline is 7 days after approval', function () {
    same('October 14, 2026, 3:45 PM', downpayment_deadline_label('2026-10-07 15:45:00'));
    same('—', downpayment_deadline_label(null));
});
test('time left labels', function () {
    same('2 days left', downpayment_time_left_label(2 * 86400));
    same('1 day left', downpayment_time_left_label(86400));
    same('5 hours left', downpayment_time_left_label(5 * 3600 + 10));
    same('less than an hour left', downpayment_time_left_label(60));
    same('overdue', downpayment_time_left_label(0));
});
test('seeded services have unique names, a price and a real section', function () {
    $services = pricing_seed_services();
    $names = array_column($services, 'name');
    same(count($names), count(array_unique($names)), 'unique names');
    foreach ($services as $s) {
        same(true, $s['price'] > 0, "{$s['name']} has a price");
        same(true, isset(pricing_seed_sections()[$s['section']]), "{$s['name']} section exists");
        same(true, isset(service_form_types()[$s['booking_form']]), "{$s['name']} form exists");
    }
});
test('.env values are read, with quotes, symbols and comments', function () {
    $file = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($file, "# note\nT_PLAIN=a#b=c!$1\r\nT_QUOTED=\" two words \"\n T_SPACED = x \nT_EMPTY=\nnot a setting\n");
    load_env($file);
    unlink($file);
    same('a#b=c!$1', env_or('T_PLAIN', 'default'));
    same(' two words ', env_or('T_QUOTED', 'default'));
    same('x', env_or('T_SPACED', 'default'));
    same('default', env_or('T_EMPTY', 'default'));
    same('default', env_or('T_MISSING', 'default'));
});
test('a real environment variable wins over .env', function () {
    $GLOBALS['RSP_ENV']['T_BOTH'] = 'file';
    putenv('T_BOTH=server');
    same('server', env_or('T_BOTH', 'default'));
});
