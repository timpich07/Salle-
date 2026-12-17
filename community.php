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

function formatCommunityVolume(float $volume): string
{
    return rtrim(rtrim(number_format($volume, 1, ',', ' '), '0'), ',');
}

$database = database();
$userId = (int) $_SESSION['user_id'];
requireActiveAccount($database, $userId);
$settings = getUserSettings($database, $userId);
$statement = $database->prepare('SELECT username FROM users WHERE id = :user_id');
$statement->execute(['user_id' => $userId]);
$userUsername = (string) $statement->fetchColumn();
$errors = [];
$notices = [
    'request_sent' => 'Invitation envoyée.',
    'request_accepted' => 'Vous êtes maintenant amis.',
    'request_declined' => 'Invitation refusée.',
    'friend_removed' => 'Ami retiré de ta liste.',
];

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } else {
        $action = $_POST['action'] ?? '';
        $now = gmdate('Y-m-d H:i:s');

        if ($action === 'send_request') {
            $usernameValue = $_POST['username'] ?? '';
            $username = is_string($usernameValue) ? trim($usernameValue) : '';
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{2,19}$/D', $username)) {
                $errors[] = 'Saisis un pseudo valide (3 à 20 caractères : lettres, chiffres et _).';
            } else {
                $statement = $database->prepare(
                    'SELECT id FROM users
                     WHERE username = :username COLLATE NOCASE AND is_blocked = 0'
                );
                $statement->execute(['username' => $username]);
                $targetId = $statement->fetchColumn();

                if ($targetId === false) {
                    $errors[] = 'Pseudo introuvable. Vérifie celui de ton ami.';
                } elseif ((int) $targetId === $userId) {
                    $errors[] = 'Tu ne peux pas t’ajouter toi-même.';
                } else {
                    $statement = $database->prepare(
                        'SELECT status, requester_id, addressee_id
                         FROM friend_requests
                         WHERE (requester_id = ? AND addressee_id = ?)
                            OR (requester_id = ? AND addressee_id = ?)'
                    );
                    $statement->execute([$userId, (int) $targetId, (int) $targetId, $userId]);
                    $existing = $statement->fetch();

                    if ($existing && $existing['status'] === 'accepted') {
                        $errors[] = 'Cette personne est déjà dans ta liste d’amis.';
                    } elseif ($existing && (int) $existing['requester_id'] === $userId) {
                        $errors[] = 'Tu as déjà envoyé une invitation à cette personne.';
                    } elseif ($existing) {
                        $errors[] = 'Cette personne t’a déjà envoyé une invitation : tu peux l’accepter ci-dessous.';
                    } else {
                        $statement = $database->prepare(
                            'INSERT INTO friend_requests
                                (requester_id, addressee_id, status, created_at, updated_at)
                             VALUES (:requester_id, :addressee_id, \'pending\', :created_at, :updated_at)'
                        );
                        $statement->execute([
                            'requester_id' => $userId,
                            'addressee_id' => (int) $targetId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        header('Location: community.php?notice=request_sent');
                        exit;
                    }
                }
            }
        } elseif ($action === 'accept_request' || $action === 'decline_request') {
            $requestId = filter_var($_POST['request_id'] ?? '', FILTER_VALIDATE_INT);
            if ($requestId === false || $requestId < 1) {
                $errors[] = 'Cette invitation est invalide.';
            } elseif ($action === 'accept_request') {
                $statement = $database->prepare(
                    'UPDATE friend_requests
                     SET status = \'accepted\', updated_at = :updated_at
                     WHERE id = :id AND addressee_id = :user_id AND status = \'pending\'
                       AND EXISTS (
                           SELECT 1 FROM users
                           WHERE users.id = friend_requests.requester_id
                             AND users.is_blocked = 0
                       )'
                );
                $statement->execute([
                    'updated_at' => $now,
                    'id' => $requestId,
                    'user_id' => $userId,
                ]);
                if ($statement->rowCount() === 0) {
                    $errors[] = 'Cette invitation n’est plus disponible.';
                } else {
                    header('Location: community.php?notice=request_accepted');
                    exit;
                }
            } else {
                $statement = $database->prepare(
                    'DELETE FROM friend_requests
                     WHERE id = :id AND addressee_id = :user_id AND status = \'pending\''
                );
                $statement->execute(['id' => $requestId, 'user_id' => $userId]);
                if ($statement->rowCount() === 0) {
                    $errors[] = 'Cette invitation n’est plus disponible.';
                } else {
                    header('Location: community.php?notice=request_declined');
                    exit;
                }
            }
        } elseif ($action === 'remove_friend') {
            $friendId = filter_var($_POST['friend_id'] ?? '', FILTER_VALIDATE_INT);
            if ($friendId === false || $friendId < 1 || $friendId === $userId) {
                $errors[] = 'Ce profil est invalide.';
            } else {
                $statement = $database->prepare(
                    'DELETE FROM friend_requests
                     WHERE status = \'accepted\'
                       AND ((requester_id = :current_id AND addressee_id = :friend_id)
                         OR (requester_id = :friend_id AND addressee_id = :current_id))'
                );
                $statement->execute(['current_id' => $userId, 'friend_id' => $friendId]);
                if ($statement->rowCount() === 0) {
                    $errors[] = 'Cette personne ne figure plus dans tes amis.';
                } else {
                    header('Location: community.php?notice=friend_removed');
                    exit;
                }
            }
        } else {
            http_response_code(400);
            $errors[] = 'Action non reconnue.';
        }
    }
}

$noticeKey = isset($_GET['notice']) && is_string($_GET['notice']) ? $_GET['notice'] : '';
$notice = $notices[$noticeKey] ?? '';

$statement = $database->prepare(
    'SELECT friend_requests.id, users.username, friend_requests.created_at
     FROM friend_requests
     INNER JOIN users ON users.id = friend_requests.requester_id
     WHERE friend_requests.addressee_id = :user_id AND friend_requests.status = \'pending\'
       AND users.is_blocked = 0
     ORDER BY friend_requests.created_at'
);
$statement->execute(['user_id' => $userId]);
$incomingRequests = $statement->fetchAll();

$statement = $database->prepare(
    'SELECT friend_requests.id, users.username, friend_requests.created_at
     FROM friend_requests
     INNER JOIN users ON users.id = friend_requests.addressee_id
     WHERE friend_requests.requester_id = :user_id AND friend_requests.status = \'pending\'
       AND users.is_blocked = 0
     ORDER BY friend_requests.created_at'
);
$statement->execute(['user_id' => $userId]);
$sentRequests = $statement->fetchAll();

$statement = $database->prepare(
    'SELECT users.id, users.username
     FROM friend_requests
     INNER JOIN users
        ON users.id = CASE
            WHEN friend_requests.requester_id = ? THEN friend_requests.addressee_id
            ELSE friend_requests.requester_id
        END
     WHERE (friend_requests.requester_id = ? OR friend_requests.addressee_id = ?)
       AND friend_requests.status = \'accepted\'
       AND users.is_blocked = 0
     ORDER BY users.username COLLATE NOCASE'
);
$statement->execute([$userId, $userId, $userId]);
$friends = $statement->fetchAll();

$weekStart = new DateTimeImmutable('monday this week');
$weekEnd = $weekStart->modify('+6 days');
$weeklyTotals = [];
$showOnLeaderboard = (int) $settings['show_on_leaderboard'] === 1;
$friendIds = array_map(static fn(array $friend): int => (int) $friend['id'], $friends);
$statement = $database->prepare(
    'SELECT users.id
     FROM friend_requests
     INNER JOIN users
        ON users.id = CASE
            WHEN friend_requests.requester_id = ? THEN friend_requests.addressee_id
            ELSE friend_requests.requester_id
        END
     LEFT JOIN user_settings ON user_settings.user_id = users.id
     WHERE (friend_requests.requester_id = ? OR friend_requests.addressee_id = ?)
       AND friend_requests.status = \'accepted\'
       AND users.is_blocked = 0
       AND COALESCE(user_settings.show_on_leaderboard, 1) = 1'
);
$statement->execute([$userId, $userId, $userId]);
$leaderboardFriendIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));

$participantIds = $friendIds;
if ($showOnLeaderboard) {
    $participantIds[] = $userId;
}
$participantIds = array_values(array_unique($participantIds));
if ($participantIds) {
    $placeholders = implode(',', array_fill(0, count($participantIds), '?'));
    $statement = $database->prepare(
        'SELECT workout_logs.user_id,
                COUNT(DISTINCT workout_logs.id) AS session_count,
                COALESCE(SUM(workout_sets.weight_kg * workout_sets.reps), 0) AS lifted_volume
         FROM workout_logs
         LEFT JOIN workout_sets ON workout_sets.log_id = workout_logs.id
         WHERE workout_logs.user_id IN (' . $placeholders . ')
           AND workout_logs.workout_date BETWEEN ? AND ?
         GROUP BY workout_logs.user_id'
    );
    $statement->execute(array_merge(
        $participantIds,
        [$weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d')]
    ));
    foreach ($statement->fetchAll() as $row) {
        $weeklyTotals[(int) $row['user_id']] = [
            'sessions' => (int) $row['session_count'],
            'volume' => (float) $row['lifted_volume'],
        ];
    }
}

$friendHistory = [];
$friendHistoryIndexes = [];
if ($friendIds) {
    $friendPlaceholders = implode(',', array_fill(0, count($friendIds), '?'));
    $statement = $database->prepare(
        'SELECT id, user_id, workout_date
         FROM (
             SELECT id, user_id, workout_date,
                    ROW_NUMBER() OVER (
                        PARTITION BY user_id
                        ORDER BY workout_date DESC, id DESC
                    ) AS session_rank
             FROM workout_logs
             WHERE user_id IN (' . $friendPlaceholders . ')
         ) AS ranked_workouts
         WHERE session_rank <= 7
         ORDER BY user_id, workout_date DESC, id DESC'
    );
    $statement->execute($friendIds);
    foreach ($statement->fetchAll() as $workout) {
        $friendId = (int) $workout['user_id'];
        $logId = (int) $workout['id'];
        $friendHistory[$friendId][] = [
            'id' => $logId,
            'date' => $workout['workout_date'],
            'set_count' => 0,
            'title' => 'Séance enregistrée',
            'details' => [],
        ];
        $friendHistoryIndexes[$logId] = [$friendId, count($friendHistory[$friendId]) - 1];
    }

    if ($friendHistoryIndexes) {
        $logIds = array_keys($friendHistoryIndexes);
        $logPlaceholders = implode(',', array_fill(0, count($logIds), '?'));
        $statement = $database->prepare(
            'SELECT workout_logs.id AS log_id,
                    workout_logs.user_id,
                    workout_sets.exercise_order,
                    workout_sets.set_number,
                    workout_sets.weight_kg,
                    workout_sets.reps,
                    workout_sets.exercise_key,
                    custom_exercises.name AS custom_name
             FROM workout_logs
             INNER JOIN workout_sets ON workout_sets.log_id = workout_logs.id
             LEFT JOIN custom_exercises ON custom_exercises.id = workout_sets.custom_exercise_id
             WHERE workout_logs.id IN (' . $logPlaceholders . ')
               AND workout_logs.user_id IN (' . $friendPlaceholders . ')
             ORDER BY workout_logs.user_id,
                      workout_logs.workout_date DESC,
                      workout_sets.exercise_order,
                      workout_sets.set_number'
        );
        $statement->execute(array_merge($logIds, $friendIds));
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

        foreach ($statement->fetchAll() as $set) {
            $logId = (int) $set['log_id'];
            [$friendId, $workoutIndex] = $friendHistoryIndexes[$logId];
            $exerciseOrder = (int) $set['exercise_order'];
            if (!isset($friendHistory[$friendId][$workoutIndex]['details'][$exerciseOrder])) {
                $friendHistory[$friendId][$workoutIndex]['details'][$exerciseOrder] = [
                    'name' => $set['custom_name']
                        ?? $exerciseLabels[$set['exercise_key']]
                        ?? 'Machine',
                    'sets' => [],
                ];
            }
            $friendHistory[$friendId][$workoutIndex]['set_count']++;
            $friendHistory[$friendId][$workoutIndex]['details'][$exerciseOrder]['sets'][] = [
                'number' => (int) $set['set_number'],
                'weight' => (float) $set['weight_kg'],
                'reps' => (int) $set['reps'],
            ];
        }

        foreach ($friendHistory as &$workouts) {
            foreach ($workouts as &$workout) {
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
        unset($workouts);
    }
}

$leaderboard = [];
if ($showOnLeaderboard) {
    $leaderboard[] = [
        'id' => $userId,
        'username' => $userUsername,
        'is_current_user' => true,
        'sessions' => $weeklyTotals[$userId]['sessions'] ?? 0,
    ];
}
foreach ($friends as $friend) {
    $friendId = (int) $friend['id'];
    if (!in_array($friendId, $leaderboardFriendIds, true)) {
        continue;
    }

    $leaderboard[] = [
        'id' => $friendId,
        'username' => $friend['username'],
        'is_current_user' => false,
        'sessions' => $weeklyTotals[$friendId]['sessions'] ?? 0,
    ];
}
usort($leaderboard, static function (array $first, array $second): int {
    return ($second['sessions'] <=> $first['sessions'])
        ?: strcasecmp($first['username'], $second['username']);
});

$rank = 0;
$previousSessionCount = null;
foreach ($leaderboard as $index => &$player) {
    if ($player['sessions'] !== $previousSessionCount) {
        $rank = $index + 1;
        $previousSessionCount = $player['sessions'];
    }
    $player['rank'] = $rank;
}
unset($player);

$weekLabel = $weekStart->format('d/m') . ' – ' . $weekEnd->format('d/m');
$theme = (string) $settings['theme'];
$reducedMotion = (int) $settings['reduced_motion'] === 1;
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>" data-reduced-motion="<?= $reducedMotion ? 'true' : 'false' ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Amis et défis — Picthape</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body class="profile-body community-body">
	<main class="profile-shell">
		<header class="community-header">
			<nav class="community-nav" aria-label="Navigation">
				<a href="dashboard.php">← Mon espace</a>
				<a href="training.php">Journal d’entraînement</a>
				<a href="settings.php">Paramètres</a>
			</nav>
			<p class="profile-eyebrow">PITCHAPE · ENSEMBLE</p>
			<h1>Le sport, c’est encore mieux à plusieurs.</h1>
			<p>Ajoute tes amis et encouragez-vous. Le classement mesure la régularité, pas la charge soulevée.</p>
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

		<section class="community-card invite-card">
			<div>
				<p class="profile-step">NOUVELLE INVITATION</p>
				<h2>Ajouter un ami</h2>
				<p>Recherche la personne avec son pseudo Picthape. Pas besoin de connaître son adresse e-mail.</p>
			</div>
			<form method="post" class="friend-invite-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<input type="hidden" name="action" value="send_request">
				<label for="friend-username">Pseudo</label>
				<div>
					<input id="friend-username" name="username" type="text" autocomplete="off" minlength="3" maxlength="20" pattern="[A-Za-z][A-Za-z0-9_]{2,19}" placeholder="Ex. CamilleFit" required>
					<button type="submit" class="community-primary-button">Envoyer</button>
				</div>
			</form>
		</section>

		<section class="community-card" aria-labelledby="leaderboard-title">
			<div class="community-section-heading">
				<div>
					<p class="profile-step">DÉFI DE LA SEMAINE</p>
					<h2 id="leaderboard-title">Classement · <?= htmlspecialchars($weekLabel, ENT_QUOTES, 'UTF-8') ?></h2>
				</div>
				<span class="community-trophy" aria-hidden="true">✦</span>
			</div>
			<p class="community-description">Chaque journée avec une séance enregistrée compte pour un point. Le volume additionne la charge × les répétitions de chaque série. Tes mensurations restent privées ; tes amis acceptés peuvent voir ton volume hebdomadaire et tes sept dernières séances.</p>
			<?php if ($leaderboard): ?>
				<ol class="leaderboard-list">
					<?php foreach ($leaderboard as $player): ?>
						<li class="<?= $player['is_current_user'] ? 'leaderboard-self' : '' ?>">
							<span class="leaderboard-rank"><?= (int) $player['rank'] ?></span>
							<strong>@<?= htmlspecialchars($player['username'], ENT_QUOTES, 'UTF-8') ?><?= $player['is_current_user'] ? ' (toi)' : '' ?></strong>
							<span class="leaderboard-score"><?= (int) $player['sessions'] ?> séance<?= $player['sessions'] === 1 ? '' : 's' ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php else: ?>
				<p class="community-empty">Le classement est masqué pour le moment. Tu peux modifier ce choix dans les paramètres.</p>
			<?php endif; ?>
			<?php if (!$friends && $showOnLeaderboard): ?>
				<p class="community-empty">Tu es seul·e dans le classement pour l’instant. Ajoute un ami pour lancer le défi !</p>
			<?php endif; ?>
		</section>

		<div class="community-columns">
			<section class="community-card" aria-labelledby="friends-title">
				<div class="community-section-heading">
					<div>
						<p class="profile-step">TON ÉQUIPE</p>
						<h2 id="friends-title">Mes amis <span><?= count($friends) ?></span></h2>
					</div>
				</div>
				<?php if ($friends): ?>
					<div class="community-list">
						<?php foreach ($friends as $friend): ?>
							<div class="community-list-item community-friend-card">
								<div class="community-friend-heading">
									<span class="friend-avatar" aria-hidden="true">✦</span>
									<strong>@<?= htmlspecialchars($friend['username'], ENT_QUOTES, 'UTF-8') ?></strong>
									<form method="post">
										<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
										<input type="hidden" name="action" value="remove_friend">
										<input type="hidden" name="friend_id" value="<?= (int) $friend['id'] ?>">
										<button type="submit" class="community-remove-button" aria-label="Retirer cet ami">Retirer</button>
									</form>
								</div>
								<p class="friend-weekly-volume">
									Volume soulevé cette semaine
									<strong><?= htmlspecialchars(formatCommunityVolume($weeklyTotals[(int) $friend['id']]['volume'] ?? 0), ENT_QUOTES, 'UTF-8') ?> kg</strong>
								</p>
								<details class="friend-history">
									<summary>Voir l’historique récent · <?= count($friendHistory[(int) $friend['id']] ?? []) ?> séance<?= count($friendHistory[(int) $friend['id']] ?? []) === 1 ? '' : 's' ?></summary>
									<?php if (!empty($friendHistory[(int) $friend['id']])): ?>
										<ol class="friend-workout-list">
											<?php foreach ($friendHistory[(int) $friend['id']] as $workout): ?>
												<li>
													<div class="friend-workout-heading">
														<time datetime="<?= htmlspecialchars($workout['date'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(DateTimeImmutable::createFromFormat('!Y-m-d', $workout['date'])->format('d/m/Y'), ENT_QUOTES, 'UTF-8') ?></time>
														<strong><?= htmlspecialchars($workout['title'], ENT_QUOTES, 'UTF-8') ?></strong>
														<span><?= (int) $workout['set_count'] ?> série<?= $workout['set_count'] === 1 ? '' : 's' ?></span>
													</div>
													<?php if ($workout['details']): ?>
														<div class="friend-workout-details">
															<?php foreach ($workout['details'] as $exercise): ?>
																<div>
																	<strong><?= htmlspecialchars($exercise['name'], ENT_QUOTES, 'UTF-8') ?></strong>
																	<ul>
																		<?php foreach ($exercise['sets'] as $set): ?>
																			<li>Série <?= (int) $set['number'] ?> · <?= htmlspecialchars(formatCommunityVolume($set['weight']), ENT_QUOTES, 'UTF-8') ?> kg × <?= (int) $set['reps'] ?> répétitions</li>
																		<?php endforeach; ?>
																	</ul>
																</div>
															<?php endforeach; ?>
														</div>
													<?php else: ?>
														<p class="community-empty">Aucune série détaillée pour cette séance.</p>
													<?php endif; ?>
												</li>
											<?php endforeach; ?>
										</ol>
									<?php else: ?>
										<p class="community-empty">Aucune séance enregistrée pour le moment.</p>
									<?php endif; ?>
								</details>
							</div>
						<?php endforeach; ?>
					</div>
				<?php else: ?>
					<p class="community-empty">Tes amis apparaîtront ici après acceptation de l’invitation.</p>
				<?php endif; ?>
			</section>

			<section class="community-card" aria-labelledby="requests-title">
				<div class="community-section-heading">
					<div>
						<p class="profile-step">INVITATIONS</p>
						<h2 id="requests-title">Demandes reçues</h2>
					</div>
				</div>
				<?php if ($incomingRequests): ?>
					<div class="community-list">
						<?php foreach ($incomingRequests as $request): ?>
							<div class="community-list-item request-item">
								<strong>@<?= htmlspecialchars($request['username'], ENT_QUOTES, 'UTF-8') ?></strong>
								<div class="request-actions">
									<form method="post">
										<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
										<input type="hidden" name="action" value="accept_request">
										<input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
										<button type="submit" class="community-accept-button">Accepter</button>
									</form>
									<form method="post">
										<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
										<input type="hidden" name="action" value="decline_request">
										<input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
										<button type="submit" class="community-remove-button">Refuser</button>
									</form>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php else: ?>
					<p class="community-empty">Aucune nouvelle demande pour le moment.</p>
				<?php endif; ?>

				<?php if ($sentRequests): ?>
					<h3 class="sent-requests-title">En attente</h3>
					<div class="community-list">
						<?php foreach ($sentRequests as $request): ?>
							<div class="community-list-item">
								<strong>@<?= htmlspecialchars($request['username'], ENT_QUOTES, 'UTF-8') ?></strong>
								<span class="request-pending">Invitation envoyée</span>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<footer class="profile-footer">
			<p>On progresse mieux quand on s’encourage.</p>
			<div><a href="settings.php">Paramètres</a><a href="dashboard.php">Retour au programme</a></div>
		</footer>
	</main>
</body>
</html>
