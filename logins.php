<?php
/**
 * logins.php — Rewind Studio login processor
 *
 * Fixed: Facebook login used $new_id from $stmt_insert->insert_id BEFORE
 *        $stmt_insert was defined (undefined variable / logic crash).
 * Fixed: Google login new-user branch stored only the string name instead
 *        of the full user array in $_SESSION['user'].
 * Fixed: session_set_cookie_params added for session hardening.
 * Fixed: session_regenerate_id() added after login to prevent fixation.
 */
require_once __DIR__ . '/config.php';
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => APP_IS_HTTPS,    // true automatically when served over HTTPS
]);
session_start();
include("db.php");

// ── Standard username/password login ──────────────────────────────────────────
if (!empty($_POST['username']) && !empty($_POST['password'])) {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ? OR username = ?");
    $stmt->bind_param("ss", $username, $username);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        if (password_verify($password, $row['password'])) {
            session_regenerate_id(true); // prevent session fixation
            $_SESSION['user'] = [
                'id'        => $row['id'],
                'full_name' => $row['full_name'],
                'email'     => $row['email'],
            ];
            $_SESSION['login_success'] = "Welcome back, " . htmlspecialchars($row['full_name']) . "!";
            header("Location: dashboard.php");
            exit();
        } else {
            $_SESSION['login_error'] = "Invalid password!";
        }
    } else {
        $_SESSION['login_error'] = "User not found!";
    }
    header("Location: login.php");
    exit();
}

// ── Google Login ───────────────────────────────────────────────────────────────
if (!empty($_POST['google_id']) && !empty($_POST['email'])) {
    $google_id = trim($_POST['google_id']);
    $email     = trim($_POST['email']);
    $full_name = trim($_POST['full_name'] ?? 'Google User');

    $stmt = $conn->prepare("SELECT * FROM users WHERE google_id = ? OR email = ?");
    $stmt->bind_param("ss", $google_id, $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'        => $row['id'],
            'full_name' => $row['full_name'],
            'email'     => $row['email'],
        ];
    } else {
        $stmt_insert = $conn->prepare("INSERT INTO users (full_name, email, google_id) VALUES (?, ?, ?)");
        $stmt_insert->bind_param("sss", $full_name, $email, $google_id);
        $stmt_insert->execute();
        $new_id = $stmt_insert->insert_id; // ← must come AFTER execute()
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'        => $new_id,
            'full_name' => $full_name,
            'email'     => $email,
        ];
    }
    header("Location: dashboard.php");
    exit();
}

// ── Facebook Login ─────────────────────────────────────────────────────────────
if (!empty($_POST['facebook_id']) && !empty($_POST['email'])) {
    $facebook_id = trim($_POST['facebook_id']);
    $email       = trim($_POST['email']);
    $full_name   = trim($_POST['full_name'] ?? 'Facebook User');

    $stmt = $conn->prepare("SELECT * FROM users WHERE facebook_id = ? OR email = ?");
    $stmt->bind_param("ss", $facebook_id, $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'        => $row['id'],
            'full_name' => $row['full_name'],
            'email'     => $row['email'],
        ];
    } else {
        $stmt_insert = $conn->prepare("INSERT INTO users (full_name, email, facebook_id) VALUES (?, ?, ?)");
        $stmt_insert->bind_param("sss", $full_name, $email, $facebook_id);
        $stmt_insert->execute();
        $new_id = $stmt_insert->insert_id; // ← fixed: was referencing $new_id before assignment
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'        => $new_id,
            'full_name' => $full_name,
            'email'     => $email,
        ];
    }
    header("Location: dashboard.php");
    exit();
}
