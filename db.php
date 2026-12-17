<?php

declare(strict_types=1);

function createAvailableUsername(PDO $database, string $name): string
{
    $transliterated = function_exists('iconv')
        ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)
        : false;
    $base = preg_replace('/[^A-Za-z0-9]/', '', $transliterated !== false ? $transliterated : $name) ?? '';
    if ($base === '' || !ctype_alpha($base[0])) {
        $base = 'membre' . $base;
    }
    $base = substr($base, 0, 20);
    $candidate = $base;
    $suffix = 2;
    $statement = $database->prepare(
        'SELECT 1 FROM users WHERE username = :username COLLATE NOCASE LIMIT 1'
    );

    while (true) {
        $statement->execute(['username' => $candidate]);
        if ($statement->fetchColumn() === false) {
            return $candidate;
        }

        $suffixText = (string) $suffix++;
        $candidate = substr($base, 0, 20 - strlen($suffixText)) . $suffixText;
    }
}

function getUserSettings(PDO $database, int $userId): array
{
    $statement = $database->prepare(
        'INSERT OR IGNORE INTO user_settings (user_id) VALUES (:user_id)'
    );
    $statement->execute(['user_id' => $userId]);

    $statement = $database->prepare('SELECT * FROM user_settings WHERE user_id = :user_id');
    $statement->execute(['user_id' => $userId]);
    $settings = $statement->fetch();
    if (!$settings) {
        throw new RuntimeException('Unable to load user settings.');
    }

    return $settings;
}

function isAdmin(PDO $database, int $userId): bool
{
    $statement = $database->prepare('SELECT is_admin FROM users WHERE id = :user_id');
    $statement->execute(['user_id' => $userId]);

    return (int) $statement->fetchColumn() === 1;
}

function requireActiveAccount(PDO $database, int $userId): void
{
    $statement = $database->prepare('SELECT is_blocked FROM users WHERE id = :user_id');
    $statement->execute(['user_id' => $userId]);
    $isBlocked = $statement->fetchColumn();

    if ($isBlocked === false || (int) $isBlocked === 1) {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php?account_blocked=1');
        exit;
    }
}

function database(): PDO
{
    static $database = null;

    if ($database instanceof PDO) {
        return $database;
    }

    $database = new PDO(
        'sqlite:' . __DIR__ . DIRECTORY_SEPARATOR . 'application.sqlite',
        null,
        null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    $database->exec('PRAGMA foreign_keys = ON');

    $database->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            username TEXT COLLATE NOCASE,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT,
            google_sub TEXT UNIQUE,
            is_admin INTEGER NOT NULL DEFAULT 0 CHECK (is_admin IN (0, 1)),
            is_blocked INTEGER NOT NULL DEFAULT 0 CHECK (is_blocked IN (0, 1)),
            created_at TEXT NOT NULL
        )'
    );

    $columns = $database->query('PRAGMA table_info(users)')->fetchAll();
    $passwordHashIsRequired = false;
    $hasGoogleSubject = false;
    $hasUsername = false;
    $hasAdminRole = false;
    $hasBlockedStatus = false;

    foreach ($columns as $column) {
        if ($column['name'] === 'password_hash' && (int) $column['notnull'] === 1) {
            $passwordHashIsRequired = true;
        }
        if ($column['name'] === 'google_sub') {
            $hasGoogleSubject = true;
        }
        if ($column['name'] === 'username') {
            $hasUsername = true;
        }
        if ($column['name'] === 'is_admin') {
            $hasAdminRole = true;
        }
        if ($column['name'] === 'is_blocked') {
            $hasBlockedStatus = true;
        }
    }

    if ($passwordHashIsRequired) {
        $googleSubjectColumn = $hasGoogleSubject ? 'google_sub' : 'NULL';
        $usernameColumn = $hasUsername ? 'username' : 'NULL';
        $adminRoleColumn = $hasAdminRole ? 'is_admin' : '0';
        $blockedStatusColumn = $hasBlockedStatus ? 'is_blocked' : '0';
        $database->beginTransaction();
        $database->exec(
            'CREATE TABLE users_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                username TEXT COLLATE NOCASE,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT,
                google_sub TEXT UNIQUE,
                is_admin INTEGER NOT NULL DEFAULT 0 CHECK (is_admin IN (0, 1)),
                is_blocked INTEGER NOT NULL DEFAULT 0 CHECK (is_blocked IN (0, 1)),
                created_at TEXT NOT NULL
            )'
        );
        $database->exec(
            'INSERT INTO users_new
                (id, name, username, email, password_hash, google_sub, is_admin, is_blocked, created_at)
             SELECT id, name, ' . $usernameColumn . ', email, password_hash, '
                . $googleSubjectColumn . ', ' . $adminRoleColumn . ', ' . $blockedStatusColumn . ', created_at
             FROM users'
        );
        $database->exec('DROP TABLE users');
        $database->exec('ALTER TABLE users_new RENAME TO users');
        $database->commit();
        $hasUsername = true;
        $hasAdminRole = true;
        $hasBlockedStatus = true;
    } elseif (!$hasGoogleSubject) {
        $database->exec('ALTER TABLE users ADD COLUMN google_sub TEXT UNIQUE');
    }

    if (!$hasAdminRole) {
        $database->exec(
            'ALTER TABLE users ADD COLUMN is_admin
             INTEGER NOT NULL DEFAULT 0 CHECK (is_admin IN (0, 1))'
        );
    }

    if (!$hasBlockedStatus) {
        $database->exec(
            'ALTER TABLE users ADD COLUMN is_blocked
             INTEGER NOT NULL DEFAULT 0 CHECK (is_blocked IN (0, 1))'
        );
    }

    if (!$hasUsername) {
        $database->exec('ALTER TABLE users ADD COLUMN username TEXT COLLATE NOCASE');
    }

    $hasUsernameIndex = false;
    foreach ($database->query('PRAGMA index_list(users)')->fetchAll() as $index) {
        if ($index['name'] === 'users_username_unique') {
            $hasUsernameIndex = true;
            break;
        }
    }
    $hasUsersWithoutUsername = $database->query(
        'SELECT 1 FROM users WHERE username IS NULL OR username = \'\' LIMIT 1'
    )->fetchColumn() !== false;

    if (!$hasUsernameIndex || $hasUsersWithoutUsername) {
        $database->beginTransaction();
        try {
            $usersWithoutUsername = $database->query(
                'SELECT id, name FROM users WHERE username IS NULL OR username = \'\' ORDER BY id'
            )->fetchAll();
            $updateUsername = $database->prepare(
                'UPDATE users SET username = :username WHERE id = :id AND (username IS NULL OR username = \'\')'
            );
            foreach ($usersWithoutUsername as $user) {
                $updateUsername->execute([
                    'username' => createAvailableUsername($database, (string) $user['name']),
                    'id' => (int) $user['id'],
                ]);
            }
            $database->exec(
                'CREATE UNIQUE INDEX IF NOT EXISTS users_username_unique
                 ON users(username COLLATE NOCASE)'
            );
            $database->commit();
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    }

    $database->exec(
        'CREATE TABLE IF NOT EXISTS user_profiles (
            user_id INTEGER PRIMARY KEY,
            height_cm INTEGER NOT NULL,
            weight_kg REAL NOT NULL,
            goal TEXT NOT NULL,
            goal_details TEXT NOT NULL DEFAULT \'\',
            updated_at TEXT NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $database->exec(
        'CREATE TABLE IF NOT EXISTS workout_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            workout_date TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE (user_id, workout_date),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $database->exec(
        'CREATE TABLE IF NOT EXISTS custom_exercises (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL COLLATE NOCASE,
            created_at TEXT NOT NULL,
            UNIQUE (user_id, name),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $database->exec(
        'CREATE TABLE IF NOT EXISTS workout_sets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            log_id INTEGER NOT NULL,
            exercise_key TEXT NOT NULL,
            custom_exercise_id INTEGER,
            exercise_order INTEGER NOT NULL,
            set_number INTEGER NOT NULL,
            weight_kg REAL NOT NULL,
            reps INTEGER NOT NULL,
            UNIQUE (log_id, exercise_order, set_number),
            FOREIGN KEY (log_id) REFERENCES workout_logs(id) ON DELETE CASCADE,
            FOREIGN KEY (custom_exercise_id) REFERENCES custom_exercises(id) ON DELETE SET NULL
        )'
    );

    $workoutSetColumns = $database->query('PRAGMA table_info(workout_sets)')->fetchAll();
    $hasCustomExerciseId = false;
    foreach ($workoutSetColumns as $column) {
        if ($column['name'] === 'custom_exercise_id') {
            $hasCustomExerciseId = true;
            break;
        }
    }
    if (!$hasCustomExerciseId) {
        $database->exec(
            'ALTER TABLE workout_sets ADD COLUMN custom_exercise_id
             INTEGER REFERENCES custom_exercises(id) ON DELETE SET NULL'
        );
    }

    $database->exec(
        'CREATE TABLE IF NOT EXISTS friend_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            requester_id INTEGER NOT NULL,
            addressee_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'pending\' CHECK (status IN (\'pending\', \'accepted\')),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            CHECK (requester_id <> addressee_id),
            UNIQUE (requester_id, addressee_id),
            FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (addressee_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $database->exec(
        'CREATE TABLE IF NOT EXISTS user_settings (
            user_id INTEGER PRIMARY KEY,
            theme TEXT NOT NULL DEFAULT \'ember\' CHECK (theme IN (\'ember\', \'ocean\', \'forest\', \'rose\', \'light\')),
            weekly_goal INTEGER NOT NULL DEFAULT 3 CHECK (weekly_goal BETWEEN 1 AND 7),
            show_on_leaderboard INTEGER NOT NULL DEFAULT 1 CHECK (show_on_leaderboard IN (0, 1)),
            reduced_motion INTEGER NOT NULL DEFAULT 0 CHECK (reduced_motion IN (0, 1)),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    return $database;
}
