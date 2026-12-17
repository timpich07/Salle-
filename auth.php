<?php

declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function response(string $message, bool $success, array $extra = []): never
{
    http_response_code($success ? 200 : 400);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    response('Méthode non autorisée.', false);
}

$token = $_POST['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    response('Session invalide. Rechargez la page.', false);
}

$action = $_POST['action'] ?? '';
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    response('Adresse e-mail invalide.', false);
}

try {
    $database = database();

    if ($action === 'register') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $usernameValue = $_POST['username'] ?? '';
        $username = is_string($usernameValue) ? trim($usernameValue) : '';
        $confirm = (string) ($_POST['confirm'] ?? '');

        if (strlen($name) < 2) {
            response('Entrez votre nom complet.', false);
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{2,19}$/D', $username)) {
            response('Le pseudo doit contenir 3 à 20 caractères : lettres, chiffres ou _, en commençant par une lettre.', false);
        }
        if (strlen($password) < 8) {
            response('Le mot de passe doit contenir au moins 8 caractères.', false);
        }
        if (!hash_equals($password, $confirm)) {
            response('Les mots de passe ne correspondent pas.', false);
        }
        if (!isset($_POST['terms'])) {
            response('Vous devez accepter les conditions.', false);
        }

        $statement = $database->prepare('SELECT id FROM users WHERE email = :email');
        $statement->execute(['email' => $email]);
        if ($statement->fetch()) {
            response('Cette adresse e-mail est déjà utilisée.', false);
        }

        $statement = $database->prepare(
            'SELECT id FROM users WHERE username = :username COLLATE NOCASE'
        );
        $statement->execute(['username' => $username]);
        if ($statement->fetch()) {
            response('Ce pseudo est déjà utilisé. Choisissez-en un autre.', false);
        }

        $statement = $database->prepare(
            'INSERT INTO users (name, username, email, password_hash, created_at)
             VALUES (:name, :username, :email, :password_hash, :created_at)'
        );
        try {
            $statement->execute([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $exception) {
            if (str_contains($exception->getMessage(), 'users_username_unique')
                || str_contains($exception->getMessage(), 'users.username')) {
                response('Ce pseudo est déjà utilisé. Choisissez-en un autre.', false);
            }
            if (str_contains($exception->getMessage(), 'users.email')) {
                response('Cette adresse e-mail est déjà utilisée.', false);
            }
            throw $exception;
        }

        response('Compte créé. Vous pouvez maintenant vous connecter.', true);
    }

    if ($action === 'login') {
        $statement = $database->prepare(
            'SELECT id, name, username, password_hash, is_blocked
             FROM users WHERE email = :email'
        );
        $statement->execute(['email' => $email]);
        $user = $statement->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            response('Adresse e-mail ou mot de passe incorrect.', false);
        }
        if ((int) $user['is_blocked'] === 1) {
            response('Ce compte est bloqué. Contactez l’administrateur.', false);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_name'] = $user['name'];
        $_SESSION['user_username'] = $user['username'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        response('Connexion réussie.', true);
    }

    response('Action invalide.', false);
} catch (Throwable $exception) {
    error_log($exception);
    response('Erreur interne du serveur.', false);
}
