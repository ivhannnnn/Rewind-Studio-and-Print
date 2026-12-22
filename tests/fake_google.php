<?php
// Stands in for Google during tests: php -S 127.0.0.1:PORT tests/fake_google.php
// The code it is given picks the person, e.g. code=new or code=unverified.
$people = [
    'new'        => ['sub' => 'g-new', 'email' => 'New.Person@example.test', 'name' => "Ana O'Brien", 'email_verified' => true],
    'client'     => ['sub' => 'g-client', 'email' => 'client@example.test', 'name' => 'Test Client', 'email_verified' => true],
    'unverified' => ['sub' => 'g-bad', 'email' => 'bad@example.test', 'name' => 'Bad', 'email_verified' => false],
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/auth') {
    header("Location: {$_GET['redirect_uri']}?" . http_build_query(['state' => $_GET['state'], 'code' => 'new']));
    exit;
}
header('Content-Type: application/json');
if ($path === '/token') {
    $ok = ($_POST['client_id'] ?? '') === 'test-id' && ($_POST['client_secret'] ?? '') === 'test-secret'
        && isset($people[$_POST['code'] ?? '']);
    echo json_encode($ok ? ['access_token' => $_POST['code']] : ['error_description' => 'bad request']);
} else {
    echo json_encode($people[substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7)] ?? []);
}
