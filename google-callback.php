<?php

declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

function failGoogleLogin(string $reason = 'failed'): never
{
    unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_created']);
    header('Location: index.php?google_error=' . rawurlencode($reason));
    exit;
}

function googleRequest(string $url, string $method, array $headers, ?string $body = null): array
{
    $options = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ];

    if ($body !== null) {
        $options['http']['content'] = $body;
    }

    $context = stream_context_create($options);
    $response = file_get_contents($url, false, $context);

    if ($response === false) {
        throw new RuntimeException('Request to Google failed.');
    }

    $statusLine = $http_response_header[0] ?? '';
    if (!preg_match('/\s2\d\d\s/', $statusLine)) {
        throw new RuntimeException('Google returned an unsuccessful response.');
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('Google returned an invalid response.');
    }

    return $data;
}

$expectedState = $_SESSION['google_oauth_state'] ?? '';
$receivedState = $_GET['state'] ?? '';
$stateCreated = (int) ($_SESSION['google_oauth_state_created'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !is_string($receivedState)
    || $expectedState === '' || !hash_equals($expectedState, $receivedState)
    || $stateCreated < time() - 600) {
    failGoogleLogin();
}

unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_created']);

if (isset($_GET['error'])) {
    failGoogleLogin($_GET['error'] === 'access_denied' ? 'cancelled' : 'failed');
}

$code = $_GET['code'] ?? '';
$clientId = getenv('GOOGLE_CLIENT_ID');
$clientSecret = getenv('GOOGLE_CLIENT_SECRET');
$redirectUri = getenv('GOOGLE_REDIRECT_URI') ?: 'http://localhost:3010/google-callback.php';

if (!is_string($code) || $code === '' || !$clientId || !$clientSecret) {
    failGoogleLogin();
}

try {
    require_once __DIR__ . '/db.php';

    $token = googleRequest(
        'https://oauth2.googleapis.com/token',
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ])
    );

    if (empty($token['access_token']) || ($token['token_type'] ?? '') !== 'Bearer') {
        throw new RuntimeException('Google did not return a bearer access token.');
    }

    $profile = googleRequest(
        'https://openidconnect.googleapis.com/v1/userinfo',
        'GET',
        ['Authorization: Bearer ' . $token['access_token'], 'Accept: application/json']
    );

    $googleSubject = $profile['sub'] ?? '';
    $email = strtolower(trim((string) ($profile['email'] ?? '')));
    $name = trim((string) ($profile['name'] ?? ''));
    $emailVerified = $profile['email_verified'] ?? false;

    if (!is_string($googleSubject) || $googleSubject === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !in_array($emailVerified, [true, 'true', 1, '1'], true)
        || $name === '') {
        throw new RuntimeException('Google profile is incomplete or unverified.');
    }

    $database = database();
    $statement = $database->prepare(
        'SELECT id, name, username, is_blocked FROM users WHERE google_sub = :google_sub'
    );
    $statement->execute(['google_sub' => $googleSubject]);
    $user = $statement->fetch();

    if ($user && (int) $user['is_blocked'] === 1) {
        unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_created']);
        header('Location: index.php?account_blocked=1');
        exit;
    }

    if (!$user) {
        $statement = $database->prepare(
            'SELECT id, name, username, google_sub, is_blocked FROM users WHERE email = :email'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();

        if ($user) {
            if ((int) $user['is_blocked'] === 1) {
                unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_state_created']);
                header('Location: index.php?account_blocked=1');
                exit;
            }
            if ($user['google_sub'] !== null && $user['google_sub'] !== $googleSubject) {
                throw new RuntimeException('Email address is linked to another Google account.');
            }

            $statement = $database->prepare('UPDATE users SET google_sub = :google_sub WHERE id = :id');
            $statement->execute(['google_sub' => $googleSubject, 'id' => $user['id']]);
        } else {
            $username = createAvailableUsername($database, $name);
            $statement = $database->prepare(
                'INSERT INTO users (name, username, email, password_hash, google_sub, created_at)
                 VALUES (:name, :username, :email, NULL, :google_sub, :created_at)'
            );
            $statement->execute([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'google_sub' => $googleSubject,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $user = ['id' => $database->lastInsertId(), 'name' => $name, 'username' => $username];
        }
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_username'] = $user['username'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    header('Location: dashboard.php');
    exit;
} catch (Throwable $exception) {
    error_log($exception);
    failGoogleLogin();
}
