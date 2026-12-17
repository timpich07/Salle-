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

$database = database();
$userId = (int) $_SESSION['user_id'];
requireActiveAccount($database, $userId);
if (!isAdmin($database, $userId)) {
    http_response_code(403);
    exit('Accès réservé à l’administrateur.');
}

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$errors = [];
$notices = [
    'user_blocked' => 'Le compte a été bloqué.',
    'user_unblocked' => 'Le compte a été débloqué.',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $targetValue = $_POST['target_user_id'] ?? '';
    $targetId = is_string($targetValue) || is_int($targetValue)
        ? filter_var($targetValue, FILTER_VALIDATE_INT)
        : false;

    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } elseif (!is_string($action) || !in_array($action, ['block_user', 'unblock_user'], true)) {
        http_response_code(400);
        $errors[] = 'Action non reconnue.';
    } elseif ($targetId === false || $targetId < 1) {
        http_response_code(400);
        $errors[] = 'Ce compte est invalide.';
    } elseif ($targetId === $userId) {
        $errors[] = 'Tu ne peux pas bloquer ou débloquer ton propre compte.';
    } else {
        $statement = $database->prepare(
            'SELECT username, is_admin, is_blocked FROM users WHERE id = :user_id'
        );
        $statement->execute(['user_id' => $targetId]);
        $targetUser = $statement->fetch();

        if (!$targetUser) {
            $errors[] = 'Ce compte est introuvable.';
        } elseif ((int) $targetUser['is_admin'] === 1) {
            $errors[] = 'Un compte administrateur ne peut pas être bloqué.';
        } elseif ($action === 'block_user' && (int) $targetUser['is_blocked'] === 1) {
            $errors[] = 'Ce compte est déjà bloqué.';
        } elseif ($action === 'unblock_user' && (int) $targetUser['is_blocked'] === 0) {
            $errors[] = 'Ce compte est déjà actif.';
        } else {
            $blockedStatus = $action === 'block_user' ? 1 : 0;
            $statement = $database->prepare(
                'UPDATE users SET is_blocked = :is_blocked WHERE id = :user_id AND is_admin = 0'
            );
            $statement->execute([
                'is_blocked' => $blockedStatus,
                'user_id' => $targetId,
            ]);

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Unable to update the selected account status.');
            }

            $noticeKey = $blockedStatus === 1 ? 'user_blocked' : 'user_unblocked';
            header('Location: admin.php?notice=' . $noticeKey . '#members');
            exit;
        }
    }
}

$noticeKey = isset($_GET['notice']) && is_string($_GET['notice']) ? $_GET['notice'] : '';
$notice = $notices[$noticeKey] ?? '';

function formatAdminNumber(float $value): string
{
    return rtrim(rtrim(number_format($value, 1, ',', ' '), '0'), ',');
}

function formatAdminDate(string $date): string
{
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));

    return $parsedDate === false ? $date : $parsedDate->format('d/m/Y');
}

$goalLabels = [
    'lose_weight' => 'Perdre du poids progressivement',
    'build_muscle' => 'Développer ma force et mes muscles',
    'improve_endurance' => 'Améliorer mon endurance',
    'get_fit' => 'Me sentir plus en forme au quotidien',
    'build_habit' => 'Installer une routine régulière',
    'other' => 'Autre objectif',
];
$themeLabels = [
    'ember' => 'Picthape',
    'ocean' => 'Océan',
    'forest' => 'Forêt',
    'rose' => 'Rose',
    'light' => 'Clair',
];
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
    'custom' => 'Exercice personnalisé',
];

$statement = $database->query(
    'SELECT users.id, users.name, users.username, users.email, users.created_at,
            users.is_admin, users.is_blocked,
            user_profiles.height_cm, user_profiles.weight_kg,
            user_profiles.goal, user_profiles.goal_details,
            user_settings.theme, user_settings.weekly_goal,
            user_settings.show_on_leaderboard, user_settings.reduced_motion
     FROM users
     LEFT JOIN user_profiles ON user_profiles.user_id = users.id
     LEFT JOIN user_settings ON user_settings.user_id = users.id
     ORDER BY users.created_at DESC, users.id DESC'
);
$users = $statement->fetchAll();
$userIndexes = [];
foreach ($users as $index => &$user) {
    $userIdForRow = (int) $user['id'];
    $userIndexes[$userIdForRow] = $index;
    $user['workouts'] = [];
    $user['session_count'] = 0;
    $user['total_volume'] = 0.0;
}
unset($user);

$workoutIndexes = [];
if ($users) {
    $userIds = array_keys($userIndexes);
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $statement = $database->prepare(
        'SELECT workout_logs.id, workout_logs.user_id, workout_logs.workout_date,
                COUNT(workout_sets.id) AS set_count,
                COALESCE(SUM(workout_sets.weight_kg * workout_sets.reps), 0) AS volume
         FROM workout_logs
         LEFT JOIN workout_sets ON workout_sets.log_id = workout_logs.id
         WHERE workout_logs.user_id IN (' . $placeholders . ')
         GROUP BY workout_logs.id
         ORDER BY workout_logs.user_id, workout_logs.workout_date DESC, workout_logs.id DESC'
    );
    $statement->execute($userIds);
    foreach ($statement->fetchAll() as $workout) {
        $workoutId = (int) $workout['id'];
        $userIndex = $userIndexes[(int) $workout['user_id']];
        $users[$userIndex]['workouts'][] = [
            'id' => $workoutId,
            'date' => (string) $workout['workout_date'],
            'set_count' => (int) $workout['set_count'],
            'volume' => (float) $workout['volume'],
            'title' => 'Séance enregistrée',
            'details' => [],
        ];
        $workoutIndexes[$workoutId] = [
            $userIndex,
            count($users[$userIndex]['workouts']) - 1,
        ];
        $users[$userIndex]['session_count']++;
        $users[$userIndex]['total_volume'] += (float) $workout['volume'];
    }

    if ($workoutIndexes) {
        $statement = $database->prepare(
            'SELECT workout_logs.id AS log_id, workout_sets.exercise_order,
                    workout_sets.set_number, workout_sets.weight_kg,
                    workout_sets.reps, workout_sets.exercise_key,
                    custom_exercises.name AS custom_name
             FROM workout_logs
             INNER JOIN workout_sets ON workout_sets.log_id = workout_logs.id
             LEFT JOIN custom_exercises
                ON custom_exercises.id = workout_sets.custom_exercise_id
             WHERE workout_logs.user_id IN (' . $placeholders . ')
             ORDER BY workout_logs.id,
                      workout_sets.exercise_order,
                      workout_sets.set_number'
        );
        $statement->execute($userIds);
        foreach ($statement->fetchAll() as $set) {
            $workoutId = (int) $set['log_id'];
            [$userIndex, $workoutIndex] = $workoutIndexes[$workoutId];
            $exerciseOrder = (int) $set['exercise_order'];
            if (!isset($users[$userIndex]['workouts'][$workoutIndex]['details'][$exerciseOrder])) {
                $users[$userIndex]['workouts'][$workoutIndex]['details'][$exerciseOrder] = [
                    'name' => $set['custom_name']
                        ?? $exerciseLabels[$set['exercise_key']]
                        ?? 'Machine',
                    'sets' => [],
                ];
            }
            $users[$userIndex]['workouts'][$workoutIndex]['details'][$exerciseOrder]['sets'][] = [
                'number' => (int) $set['set_number'],
                'weight' => (float) $set['weight_kg'],
                'reps' => (int) $set['reps'],
            ];
        }

        foreach ($users as &$user) {
            foreach ($user['workouts'] as &$workout) {
                $workout['details'] = array_values($workout['details']);
                if ($workout['details']) {
                    $workout['title'] = $workout['details'][0]['name'];
                    $additionalExerciseCount = count($workout['details']) - 1;
                    if ($additionalExerciseCount > 0) {
                        $workout['title'] .= ' + ' . $additionalExerciseCount
                            . ($additionalExerciseCount === 1 ? ' autre' : ' autres');
                    }
                }
            }
            unset($workout);
        }
        unset($user);
    }
}

$settings = getUserSettings($database, $userId);
$theme = (string) $settings['theme'];
$reducedMotion = (int) $settings['reduced_motion'] === 1;
$blockedUserCount = count(array_filter(
    $users,
    static fn(array $user): bool => (int) $user['is_blocked'] === 1
));
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>" data-reduced-motion="<?= $reducedMotion ? 'true' : 'false' ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>Administration — Picthape</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body class="profile-body admin-body">
	<main class="profile-shell">
		<header class="admin-header">
			<nav class="admin-nav" aria-label="Navigation">
				<a href="dashboard.php">← Mon espace</a>
				<a href="settings.php">Paramètres</a>
			</nav>
			<p class="profile-eyebrow">PITCHAPE · ADMINISTRATION PRIVÉE</p>
			<h1>Comptes des membres</h1>
			<p>Accès réservé à ton compte administrateur. Les mots de passe et les données de connexion ne sont jamais affichés.</p>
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

		<section class="admin-summary-card" aria-label="Résumé">
			<strong><?= count($users) ?></strong>
			<span>compte<?= count($users) === 1 ? '' : 's' ?> inscrit<?= count($users) === 1 ? '' : 's' ?></span>
			<span><?= $blockedUserCount ?> bloqué<?= $blockedUserCount === 1 ? '' : 's' ?></span>
		</section>

		<section class="admin-user-list" id="members" aria-label="Liste des comptes">
			<?php foreach ($users as $user): ?>
				<?php
				$userIsBlocked = (int) $user['is_blocked'] === 1;
				$userIsAdmin = (int) $user['is_admin'] === 1;
				?>
				<details class="admin-user-card">
					<summary class="admin-user-summary">
						<span class="admin-user-identity">
							<strong><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></strong>
							<span>@<?= htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') ?></span>
						</span>
						<span><?= (int) $user['session_count'] ?> séance<?= $user['session_count'] === 1 ? '' : 's' ?></span>
						<span><?= htmlspecialchars(formatAdminNumber((float) $user['total_volume']), ENT_QUOTES, 'UTF-8') ?> kg au total</span>
						<span class="admin-account-badge<?= $userIsBlocked ? ' admin-account-badge-blocked' : '' ?>"><?= $userIsBlocked ? 'Bloqué' : ($userIsAdmin ? 'Admin' : 'Membre') ?></span>
					</summary>

					<div class="admin-user-details">
						<?php if ($userIsAdmin): ?>
							<p class="admin-readonly-note">Les comptes administrateur sont protégés contre le blocage.</p>
						<?php else: ?>
							<form method="post" class="admin-block-form" data-confirm="<?= $userIsBlocked ? 'Débloquer ce compte ? La personne pourra se reconnecter.' : 'Bloquer ce compte ? La personne sera déconnectée à sa prochaine action.' ?>">
								<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
								<input type="hidden" name="target_user_id" value="<?= (int) $user['id'] ?>">
								<input type="hidden" name="action" value="<?= $userIsBlocked ? 'unblock_user' : 'block_user' ?>">
								<button type="submit" class="<?= $userIsBlocked ? 'admin-unblock-button' : 'admin-block-button' ?>"><?= $userIsBlocked ? 'Débloquer ce compte' : 'Bloquer ce compte' ?></button>
							</form>
						<?php endif; ?>
						<section class="admin-info-section" aria-label="Informations du compte">
							<h2>Compte</h2>
							<dl class="admin-info-grid">
								<div><dt>E-mail</dt><dd><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></dd></div>
								<div><dt>Inscription</dt><dd><?= htmlspecialchars(formatAdminDate((string) $user['created_at']), ENT_QUOTES, 'UTF-8') ?></dd></div>
								<div><dt>Objectif hebdomadaire</dt><dd><?= (int) ($user['weekly_goal'] ?? 3) ?> séance<?= (int) ($user['weekly_goal'] ?? 3) === 1 ? '' : 's' ?></dd></div>
								<div><dt>Classement entre amis</dt><dd><?= (int) ($user['show_on_leaderboard'] ?? 1) === 1 ? 'Activé' : 'Masqué' ?></dd></div>
								<div><dt>Thème</dt><dd><?= htmlspecialchars($themeLabels[$user['theme']] ?? 'Picthape', ENT_QUOTES, 'UTF-8') ?></dd></div>
								<div><dt>Animations</dt><dd><?= (int) ($user['reduced_motion'] ?? 0) === 1 ? 'Réduites' : 'Normales' ?></dd></div>
							</dl>
						</section>

						<section class="admin-info-section" aria-label="Profil sportif">
							<h2>Profil sportif</h2>
							<?php if ($user['height_cm'] !== null || $user['weight_kg'] !== null || $user['goal'] !== null): ?>
								<dl class="admin-info-grid">
									<?php if ($user['height_cm'] !== null): ?>
										<div><dt>Taille</dt><dd><?= (int) $user['height_cm'] ?> cm</dd></div>
									<?php endif; ?>
									<?php if ($user['weight_kg'] !== null): ?>
										<div><dt>Poids</dt><dd><?= htmlspecialchars(formatAdminNumber((float) $user['weight_kg']), ENT_QUOTES, 'UTF-8') ?> kg</dd></div>
									<?php endif; ?>
									<?php if ($user['goal'] !== null): ?>
										<div><dt>Objectif</dt><dd><?= htmlspecialchars($goalLabels[$user['goal']] ?? 'Autre objectif', ENT_QUOTES, 'UTF-8') ?></dd></div>
									<?php endif; ?>
								</dl>
								<?php if (trim((string) $user['goal_details']) !== ''): ?>
									<p class="admin-goal-details"><?= nl2br(htmlspecialchars($user['goal_details'], ENT_QUOTES, 'UTF-8')) ?></p>
								<?php endif; ?>
							<?php else: ?>
								<p class="admin-empty">Aucun profil sportif renseigné.</p>
							<?php endif; ?>
						</section>

						<section class="admin-info-section" aria-label="Historique des séances">
							<h2>Historique des séances</h2>
							<?php if ($user['workouts']): ?>
								<div class="admin-workout-list">
									<?php foreach ($user['workouts'] as $workout): ?>
										<details class="admin-workout-card">
											<summary>
												<span><?= htmlspecialchars(formatAdminDate($workout['date']), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($workout['title'], ENT_QUOTES, 'UTF-8') ?></span>
												<span><?= (int) $workout['set_count'] ?> série<?= $workout['set_count'] === 1 ? '' : 's' ?> · <?= htmlspecialchars(formatAdminNumber((float) $workout['volume']), ENT_QUOTES, 'UTF-8') ?> kg</span>
											</summary>
											<?php if ($workout['details']): ?>
												<div class="admin-set-details">
													<?php foreach ($workout['details'] as $exercise): ?>
														<div>
															<strong><?= htmlspecialchars($exercise['name'], ENT_QUOTES, 'UTF-8') ?></strong>
															<ul>
																<?php foreach ($exercise['sets'] as $set): ?>
																	<li>Série <?= (int) $set['number'] ?> · <?= htmlspecialchars(formatAdminNumber((float) $set['weight']), ENT_QUOTES, 'UTF-8') ?> kg × <?= (int) $set['reps'] ?> répétitions</li>
																<?php endforeach; ?>
															</ul>
														</div>
													<?php endforeach; ?>
												</div>
											<?php else: ?>
												<p class="admin-empty">Aucune série détaillée pour cette séance.</p>
											<?php endif; ?>
										</details>
									<?php endforeach; ?>
								</div>
							<?php else: ?>
								<p class="admin-empty">Aucune séance enregistrée.</p>
							<?php endif; ?>
						</section>
					</div>
				</details>
			<?php endforeach; ?>
		</section>
	</main>
	<script>
		document.querySelectorAll('.admin-block-form').forEach(blockForm => {
			blockForm.addEventListener('submit', event => {
				if (!window.confirm(blockForm.dataset.confirm)) {
					event.preventDefault();
				}
			});
		});
	</script>
</body>
</html>
