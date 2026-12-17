<?php

declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/db.php';

function settingTextLength(string $value): int|false
{
    return preg_match_all('/./us', $value);
}

function csvCell(string $value): string
{
    return preg_match('/^[\s]*[=+\-@]/u', $value) === 1 ? "'" . $value : $value;
}

$database = database();
$userId = (int) $_SESSION['user_id'];
requireActiveAccount($database, $userId);
$settings = getUserSettings($database, $userId);
$statement = $database->prepare('SELECT name, username, email, password_hash, created_at FROM users WHERE id = :user_id');
$statement->execute(['user_id' => $userId]);
$user = $statement->fetch();
if (!$user) {
    session_destroy();
    header('Location: index.php');
    exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'workouts.csv') {
    $statement = $database->prepare(
        'SELECT workout_logs.workout_date,
                workout_sets.exercise_key,
                workout_sets.set_number,
                workout_sets.weight_kg,
                workout_sets.reps,
                custom_exercises.name AS custom_name
         FROM workout_logs
         INNER JOIN workout_sets ON workout_sets.log_id = workout_logs.id
         LEFT JOIN custom_exercises ON custom_exercises.id = workout_sets.custom_exercise_id
         WHERE workout_logs.user_id = :user_id
         ORDER BY workout_logs.workout_date, workout_sets.exercise_order, workout_sets.set_number'
    );
    $statement->execute(['user_id' => $userId]);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="picthape-seances.csv"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to open CSV output.');
    }

    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Date', 'Exercice', 'Serie', 'Charge (kg)', 'Repetitions'], ';', '"', '\\');
    $exerciseLabels = [
        'leg_press' => 'Presse à cuisses',
        'chest_press' => 'Presse pectorale',
        'lat_pulldown' => 'Tirage vertical',
        'seated_row' => 'Tirage horizontal',
        'leg_extension' => 'Extension des jambes',
        'leg_curl' => 'Curl jambes',
        'shoulder_press' => 'Presse épaules',
        'hip_abduction' => 'Abducteurs',
        'hip_adduction' => 'Adducteurs',
        'calf_raise' => 'Mollets à la machine',
        'smith_machine' => 'Machine guidée (Smith)',
        'other_machine' => 'Autre machine',
    ];
    while ($row = $statement->fetch()) {
        fputcsv($output, [
            $row['workout_date'],
            csvCell((string) ($row['custom_name'] ?? $exerciseLabels[$row['exercise_key']] ?? 'Machine')),
            (int) $row['set_number'],
            (string) $row['weight_kg'],
            (int) $row['reps'],
        ], ';', '"', '\\');
    }
    fclose($output);
    exit;
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$errors = [];
$notice = isset($_GET['saved']) && $_GET['saved'] === '1' ? 'Tes paramètres ont été enregistrés.' : '';
$themes = [
    'ember' => 'Picthape',
    'ocean' => 'Océan',
    'forest' => 'Forêt',
    'rose' => 'Rose',
    'light' => 'Clair',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'save_preferences') {
            $themeValue = $_POST['theme'] ?? '';
            $weeklyGoalInput = $_POST['weekly_goal'] ?? '';
            $weeklyGoalValue = is_string($weeklyGoalInput) || is_int($weeklyGoalInput)
                ? filter_var($weeklyGoalInput, FILTER_VALIDATE_INT)
                : false;
            $theme = is_string($themeValue) ? $themeValue : '';
            $showOnLeaderboard = isset($_POST['show_on_leaderboard']) ? 1 : 0;
            $reducedMotion = isset($_POST['reduced_motion']) ? 1 : 0;

            if (!array_key_exists($theme, $themes)) {
                $errors[] = 'Choisis un thème dans la liste.';
            }
            if ($weeklyGoalValue === false || $weeklyGoalValue < 1 || $weeklyGoalValue > 7) {
                $errors[] = 'Choisis un objectif compris entre 1 et 7 séances par semaine.';
            }

            if (!$errors) {
                $statement = $database->prepare(
                    'UPDATE user_settings
                     SET theme = :theme, weekly_goal = :weekly_goal,
                         show_on_leaderboard = :show_on_leaderboard,
                         reduced_motion = :reduced_motion
                     WHERE user_id = :user_id'
                );
                $statement->execute([
                    'theme' => $theme,
                    'weekly_goal' => $weeklyGoalValue,
                    'show_on_leaderboard' => $showOnLeaderboard,
                    'reduced_motion' => $reducedMotion,
                    'user_id' => $userId,
                ]);
                header('Location: settings.php?saved=1');
                exit;
            }
            $settings['theme'] = $theme;
            $settings['weekly_goal'] = $weeklyGoalValue === false ? $settings['weekly_goal'] : $weeklyGoalValue;
            $settings['show_on_leaderboard'] = $showOnLeaderboard;
            $settings['reduced_motion'] = $reducedMotion;
        } elseif ($action === 'update_profile') {
            $nameValue = $_POST['name'] ?? '';
            $usernameValue = $_POST['username'] ?? '';
            $name = is_string($nameValue) ? trim($nameValue) : '';
            $username = is_string($usernameValue) ? trim($usernameValue) : '';
            $nameLength = settingTextLength($name);

            if ($nameLength === false || $nameLength < 2 || $nameLength > 80) {
                $errors[] = 'Le nom doit contenir entre 2 et 80 caractères.';
            }
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{2,19}$/D', $username)) {
                $errors[] = 'Le pseudo doit contenir 3 à 20 caractères : lettres, chiffres et _, en commençant par une lettre.';
            }

            if (!$errors) {
                try {
                    $statement = $database->prepare(
                        'UPDATE users SET name = :name, username = :username WHERE id = :user_id'
                    );
                    $statement->execute([
                        'name' => $name,
                        'username' => $username,
                        'user_id' => $userId,
                    ]);
                    $_SESSION['user_name'] = $name;
                    $_SESSION['user_username'] = $username;
                    header('Location: settings.php?profile_saved=1');
                    exit;
                } catch (PDOException $exception) {
                    if (str_contains($exception->getMessage(), 'users_username_unique')
                        || str_contains($exception->getMessage(), 'users.username')) {
                        $errors[] = 'Ce pseudo est déjà utilisé. Choisis-en un autre.';
                    } else {
                        throw $exception;
                    }
                }
            }
            $user['name'] = $name;
            $user['username'] = $username;
        } elseif ($action === 'change_password') {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (!is_string($user['password_hash']) || $user['password_hash'] === '') {
                $errors[] = 'Ce compte utilise Google : la gestion du mot de passe se fait depuis ton compte Google.';
            } elseif (!is_string($currentPassword) || !password_verify($currentPassword, $user['password_hash'])) {
                $errors[] = 'Le mot de passe actuel est incorrect.';
            } elseif (!is_string($newPassword) || strlen($newPassword) < 8) {
                $errors[] = 'Le nouveau mot de passe doit contenir au moins 8 caractères.';
            } elseif (!is_string($confirmPassword) || !hash_equals($newPassword, $confirmPassword)) {
                $errors[] = 'La confirmation du nouveau mot de passe ne correspond pas.';
            } else {
                $statement = $database->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :user_id');
                $statement->execute([
                    'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                    'user_id' => $userId,
                ]);
                header('Location: settings.php?password_saved=1');
                exit;
            }
        } else {
            http_response_code(400);
            $errors[] = 'Action non reconnue.';
        }
    }
}

if (isset($_GET['profile_saved'])) {
    $notice = 'Ton profil a été mis à jour.';
}
if (isset($_GET['password_saved'])) {
    $notice = 'Ton mot de passe a été changé.';
}

$settings = getUserSettings($database, $userId);
$statement = $database->prepare('SELECT COUNT(*) FROM workout_logs WHERE user_id = :user_id');
$statement->execute(['user_id' => $userId]);
$totalWorkouts = (int) $statement->fetchColumn();
$theme = (string) $settings['theme'];
$reducedMotion = (int) $settings['reduced_motion'] === 1;
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>" data-reduced-motion="<?= $reducedMotion ? 'true' : 'false' ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Paramètres — Picthape</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body class="profile-body settings-body">
	<main class="profile-shell">
		<header class="settings-header">
			<nav class="settings-nav" aria-label="Navigation">
				<a href="dashboard.php">← Mon espace</a>
				<a href="training.php">Journal d’entraînement</a>
			</nav>
			<p class="profile-eyebrow">PITCHAPE · PERSONNALISATION</p>
			<h1>Paramètres</h1>
			<p>Choisis ton ambiance, règle tes préférences et garde le contrôle sur ton compte.</p>
		</header>

		<?php if ($notice !== ''): ?>
			<p class="profile-notice" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
		<?php endif; ?>
		<?php if ($errors): ?>
			<div class="profile-errors" role="alert">
				<?php foreach ($errors as $error): ?>
					<p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<section class="settings-card" aria-labelledby="appearance-title">
			<p class="profile-step">APPARENCE</p>
			<h2 id="appearance-title">Choisis ton thème</h2>
			<p>Le thème sera conservé sur tes prochaines visites.</p>
			<form method="post" class="settings-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<input type="hidden" name="action" value="save_preferences">
				<fieldset class="theme-options">
					<legend class="visually-hidden">Thème de couleur</legend>
					<?php foreach ($themes as $themeKey => $themeLabel): ?>
						<label class="theme-option theme-option-<?= htmlspecialchars($themeKey, ENT_QUOTES, 'UTF-8') ?>">
							<input type="radio" name="theme" value="<?= htmlspecialchars($themeKey, ENT_QUOTES, 'UTF-8') ?>" <?= $settings['theme'] === $themeKey ? 'checked' : '' ?>>
							<span class="theme-swatch" aria-hidden="true"></span>
							<strong><?= htmlspecialchars($themeLabel, ENT_QUOTES, 'UTF-8') ?></strong>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<div class="settings-divider"></div>
				<div class="settings-section-title">
					<div>
						<h3>Objectif hebdomadaire</h3>
						<p>Un repère motivant, à adapter à ton rythme.</p>
					</div>
					<label class="settings-select-label" for="weekly-goal">Séances / semaine
						<select id="weekly-goal" name="weekly_goal">
							<?php for ($goal = 1; $goal <= 7; $goal++): ?>
								<option value="<?= $goal ?>" <?= (int) $settings['weekly_goal'] === $goal ? 'selected' : '' ?>><?= $goal ?></option>
							<?php endfor; ?>
						</select>
					</label>
				</div>

				<label class="settings-toggle">
					<span><strong>Participer au classement entre amis</strong><small>Si tu désactives cette option, ton pseudo et tes séances hebdomadaires n’apparaîtront plus dans le classement. Tes amis acceptés pourront toujours voir ton volume hebdomadaire et ton historique récent.</small></span>
					<input type="checkbox" name="show_on_leaderboard" value="1" <?= (int) $settings['show_on_leaderboard'] === 1 ? 'checked' : '' ?>>
				</label>
				<label class="settings-toggle">
					<span><strong>Réduire les animations</strong><small>Désactive les animations décoratives dans Picthape.</small></span>
					<input type="checkbox" name="reduced_motion" value="1" <?= $reducedMotion ? 'checked' : '' ?>>
				</label>
				<button class="settings-save-button" type="submit">Enregistrer mes préférences</button>
			</form>
		</section>

		<section class="settings-card" aria-labelledby="profile-settings-title">
			<p class="profile-step">PROFIL</p>
			<h2 id="profile-settings-title">Tes informations</h2>
			<p>Ton pseudo est utilisé pour les invitations et le classement.</p>
			<form method="post" class="settings-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<input type="hidden" name="action" value="update_profile">
				<div class="settings-profile-grid">
					<label for="settings-name">Nom affiché
						<input id="settings-name" name="name" type="text" minlength="2" maxlength="80" autocomplete="name" value="<?= htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8') ?>" required>
					</label>
					<label for="settings-username">Pseudo unique
						<input id="settings-username" name="username" type="text" minlength="3" maxlength="20" pattern="[A-Za-z][A-Za-z0-9_]{2,19}" autocomplete="nickname" value="<?= htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8') ?>" required>
						<small>3 à 20 caractères : lettres, chiffres et _, en commençant par une lettre.</small>
					</label>
				</div>
				<label class="settings-readonly">Adresse e-mail
					<input type="email" value="<?= htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') ?>" readonly>
					<small>L’adresse e-mail n’est pas modifiable depuis cette page.</small>
				</label>
				<button class="settings-save-button" type="submit">Mettre à jour mon profil</button>
			</form>
		</section>

		<section class="settings-card" aria-labelledby="security-title">
			<p class="profile-step">SÉCURITÉ</p>
			<h2 id="security-title">Mot de passe</h2>
			<?php if (is_string($user['password_hash']) && $user['password_hash'] !== ''): ?>
				<p>Choisis un mot de passe unique d’au moins 8 caractères.</p>
				<form method="post" class="settings-form">
					<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
					<input type="hidden" name="action" value="change_password">
					<div class="settings-profile-grid">
						<label for="current-password">Mot de passe actuel
							<input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
						</label>
						<span></span>
						<label for="new-password">Nouveau mot de passe
							<input id="new-password" name="new_password" type="password" minlength="8" autocomplete="new-password" required>
						</label>
						<label for="confirm-password">Confirmer le nouveau mot de passe
							<input id="confirm-password" name="confirm_password" type="password" minlength="8" autocomplete="new-password" required>
						</label>
					</div>
					<button class="settings-save-button" type="submit">Changer mon mot de passe</button>
				</form>
			<?php else: ?>
				<p>Ce compte est connecté avec Google. Gère son mot de passe depuis ton compte Google.</p>
			<?php endif; ?>
		</section>

		<section class="settings-card settings-data-card" aria-labelledby="data-title">
			<div>
				<p class="profile-step">TES DONNÉES</p>
				<h2 id="data-title">Garde une copie de tes séances</h2>
				<p><?= $totalWorkouts ?> séance<?= $totalWorkouts === 1 ? '' : 's' ?> enregistrée<?= $totalWorkouts === 1 ? '' : 's' ?> dans ton journal. L’export contient les dates, exercices, charges et répétitions.</p>
			</div>
			<a class="settings-export-link" href="settings.php?export=workouts.csv">Télécharger mes séances (CSV) <span aria-hidden="true">↓</span></a>
		</section>

		<footer class="profile-footer">
			<a href="dashboard.php">Retour au programme</a>
			<a href="logout.php">Se déconnecter</a>
		</footer>
	</main>
</body>
</html>
