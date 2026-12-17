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

function isValidWorkoutDate(mixed $value): bool
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return $date !== false
        && $date->format('Y-m-d') === $value
        && $value <= date('Y-m-d');
}

function formatWorkoutWeight(float $weight): string
{
    return rtrim(rtrim(number_format($weight, 1, '.', ''), '0'), '.');
}

function formatWorkoutVolume(float $volume): string
{
    return rtrim(rtrim(number_format($volume, 1, ',', ' '), '0'), ',');
}

function machineIllustration(string $exercise, array $images): string
{
    if ($exercise === 'custom:new' || str_starts_with($exercise, 'custom:')) {
        return 'machine-custom.svg';
    }

    return $images[$exercise] ?? 'machine-custom.svg';
}

function buildWorkoutChart(array $points): array
{
    $width = 540;
    $height = 210;
    $left = 48;
    $right = 18;
    $top = 20;
    $bottom = 38;
    $plotWidth = $width - $left - $right;
    $plotHeight = $height - $top - $bottom;
    $weights = array_map(static fn(array $point): float => (float) $point['top_weight'], $points);
    $minimum = min($weights);
    $maximum = max($weights);
    $spread = $maximum - $minimum;

    if ($spread === 0.0) {
        $spread = max($maximum * 0.2, 5);
    }

    $scaleMinimum = max(0, $minimum - $spread * 0.15);
    $scaleMaximum = $maximum + $spread * 0.15;
    if ($scaleMaximum === $scaleMinimum) {
        $scaleMaximum = $scaleMinimum + 1;
    }

    $chartPoints = [];
    foreach ($points as $index => $point) {
        $x = count($points) === 1
            ? $left + $plotWidth / 2
            : $left + $plotWidth * $index / (count($points) - 1);
        $y = $top + ($scaleMaximum - (float) $point['top_weight'])
            / ($scaleMaximum - $scaleMinimum) * $plotHeight;
        $chartPoints[] = [
            'x' => number_format($x, 1, '.', ''),
            'y' => number_format($y, 1, '.', ''),
            'date' => DateTimeImmutable::createFromFormat('!Y-m-d', $point['workout_date'])->format('d/m'),
            'weight' => formatWorkoutWeight((float) $point['top_weight']),
        ];
    }

    $ticks = [];
    foreach ([0, 0.5, 1] as $position) {
        $ticks[] = [
            'y' => number_format($top + $plotHeight * $position, 1, '.', ''),
            'value' => formatWorkoutWeight($scaleMaximum - ($scaleMaximum - $scaleMinimum) * $position),
        ];
    }

    $labelIndexes = array_unique([0, (int) floor((count($points) - 1) / 2), count($points) - 1]);
    $dateLabels = [];
    foreach ($labelIndexes as $index) {
        $x = count($points) === 1
            ? $left + $plotWidth / 2
            : $left + $plotWidth * $index / (count($points) - 1);
        $dateLabels[] = [
            'x' => number_format($x, 1, '.', ''),
            'date' => $chartPoints[$index]['date'],
        ];
    }

    return [
        'points' => $chartPoints,
        'path' => implode(' ', array_map(
            static fn(array $point, int $index): string =>
                ($index === 0 ? 'M ' : 'L ') . $point['x'] . ' ' . $point['y'],
            $chartPoints,
            array_keys($chartPoints)
        )),
        'ticks' => $ticks,
        'date_labels' => $dateLabels,
    ];
}

$userId = (int) $_SESSION['user_id'];
$name = htmlspecialchars((string) $_SESSION['user_name'], ENT_QUOTES, 'UTF-8');
$exercises = [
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
$machineImages = [
    'leg_press' => 'machine-legs.svg',
    'leg_extension' => 'machine-legs.svg',
    'leg_curl' => 'machine-legs.svg',
    'hip_abduction' => 'machine-legs.svg',
    'hip_adduction' => 'machine-legs.svg',
    'calf_raise' => 'machine-legs.svg',
    'chest_press' => 'machine-push.svg',
    'shoulder_press' => 'machine-push.svg',
    'smith_machine' => 'machine-push.svg',
    'lat_pulldown' => 'machine-pull.svg',
    'seated_row' => 'machine-pull.svg',
    'other_machine' => 'machine-custom.svg',
];
$database = database();
requireActiveAccount($database, $userId);
$settings = getUserSettings($database, $userId);
$customStatement = $database->prepare(
    'SELECT id, name FROM custom_exercises WHERE user_id = :user_id ORDER BY name COLLATE NOCASE'
);
$customStatement->execute(['user_id' => $userId]);
$customExercises = $customStatement->fetchAll();
$customExercisesById = [];
foreach ($customExercises as $customExercise) {
    $customExercisesById[(int) $customExercise['id']] = $customExercise['name'];
}
$errors = [];
$formExercises = [];
$validatedExercises = [];
$today = date('Y-m-d');
$requestedDate = $_GET['date'] ?? '';
$workoutDate = isValidWorkoutDate($requestedDate) ? $requestedDate : $today;
$workoutSaved = isset($_GET['saved']) && $_GET['saved'] === '1';
$workoutDeleted = isset($_GET['deleted']) && $_GET['deleted'] === '1';

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$isDeleteAction = ($_POST['action'] ?? '') === 'delete_workout';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isDeleteAction) {
    $token = $_POST['csrf_token'] ?? '';
    $postedDate = $_POST['workout_date'] ?? '';

    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } elseif (!isValidWorkoutDate($postedDate)) {
        http_response_code(400);
        $errors[] = 'La date de cette séance est invalide.';
    } else {
        $statement = $database->prepare(
            'DELETE FROM workout_logs
             WHERE user_id = :user_id AND workout_date = :workout_date'
        );
        $statement->execute([
            'user_id' => $userId,
            'workout_date' => $postedDate,
        ]);

        if ($statement->rowCount() === 0) {
            $errors[] = 'Cette séance est déjà supprimée ou introuvable.';
        } else {
            header('Location: training.php?deleted=1#workout-history');
            exit;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isDeleteAction) {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } else {
        $postedDate = $_POST['workout_date'] ?? '';
        if (!isValidWorkoutDate($postedDate)) {
            $errors[] = 'Choisis une date valide, qui ne se trouve pas dans le futur.';
        } else {
            $workoutDate = $postedDate;
        }

        $submittedExercises = $_POST['exercises'] ?? [];
        if (!is_array($submittedExercises) || count($submittedExercises) < 1 || count($submittedExercises) > 12) {
            $errors[] = 'Ajoute entre 1 et 12 exercices à ta séance.';
            $submittedExercises = is_array($submittedExercises) ? array_slice($submittedExercises, 0, 12) : [];
        }

        foreach (array_values($submittedExercises) as $exerciseIndex => $submittedExercise) {
            if (!is_array($submittedExercise)) {
                $errors[] = 'Un exercice de la séance est invalide.';
                continue;
            }

            $exerciseSelection = $submittedExercise['exercise'] ?? '';
            $submittedSets = $submittedExercise['sets'] ?? [];
            $exerciseSelection = is_string($exerciseSelection) ? $exerciseSelection : '';
            $customNameValue = $submittedExercise['custom_name'] ?? '';
            $customName = is_string($customNameValue) ? trim($customNameValue) : '';
            $exerciseKey = '';
            $customExerciseId = null;
            $exerciseIsValid = false;
            $setsForForm = [];

            if (array_key_exists($exerciseSelection, $exercises)) {
                $exerciseKey = $exerciseSelection;
                $exerciseIsValid = true;
            } elseif ($exerciseSelection === 'custom:new') {
                $exerciseKey = 'custom';
                $customNameLength = preg_match_all('/./us', $customName);
                if ($customNameValue !== '' && !is_string($customNameValue)) {
                    $errors[] = 'Le nom de ton exercice est invalide.';
                } elseif ($customNameLength === false || $customNameLength < 2 || $customNameLength > 60) {
                    $errors[] = 'Saisis un nom de 2 à 60 caractères pour cet exercice.';
                } else {
                    $exerciseIsValid = true;
                }
            } elseif (preg_match('/^custom:(\d+)$/', $exerciseSelection, $customMatch)) {
                $customExerciseId = (int) $customMatch[1];
                if (isset($customExercisesById[$customExerciseId])) {
                    $exerciseKey = 'custom';
                    $customName = $customExercisesById[$customExerciseId];
                    $exerciseIsValid = true;
                } else {
                    $errors[] = 'Cette machine personnalisée est introuvable.';
                }
            } else {
                $errors[] = 'Choisis une machine dans la liste.';
            }
            if (!is_array($submittedSets) || count($submittedSets) < 1 || count($submittedSets) > 12) {
                $errors[] = 'Chaque exercice doit contenir entre 1 et 12 séries.';
                $submittedSets = is_array($submittedSets) ? array_slice($submittedSets, 0, 12) : [];
            }

            $setsForSave = [];
            foreach (array_values($submittedSets) as $setIndex => $submittedSet) {
                if (!is_array($submittedSet)) {
                    $errors[] = 'Une série est invalide.';
                    continue;
                }

                $weightText = trim((string) ($submittedSet['weight_kg'] ?? ''));
                $repsText = trim((string) ($submittedSet['reps'] ?? ''));
                $setsForForm[] = ['weight_kg' => $weightText, 'reps' => $repsText];
                $weightValue = filter_var($weightText, FILTER_VALIDATE_FLOAT);
                $repsValue = filter_var($repsText, FILTER_VALIDATE_INT);

                if ($weightValue === false || $weightValue < 0 || $weightValue > 1000) {
                    $errors[] = 'Saisis une charge entre 0 et 1 000 kg pour chaque série.';
                }
                if ($repsValue === false || $repsValue < 1 || $repsValue > 200) {
                    $errors[] = 'Saisis entre 1 et 200 répétitions pour chaque série.';
                }

                if ($weightValue !== false && $weightValue >= 0 && $weightValue <= 1000
                    && $repsValue !== false && $repsValue >= 1 && $repsValue <= 200) {
                    $setsForSave[] = ['weight_kg' => (float) $weightValue, 'reps' => (int) $repsValue];
                }
            }

            $formExercises[] = [
                'exercise' => $exerciseSelection,
                'custom_name' => $customName,
                'sets' => $setsForForm,
            ];
            if ($exerciseIsValid && $setsForSave) {
                $validatedExercises[] = [
                    'exercise' => $exerciseKey,
                    'custom_exercise_id' => $customExerciseId,
                    'custom_name' => $customName,
                    'sets' => $setsForSave,
                ];
            }
        }

        if (!$errors && count($validatedExercises) === count($formExercises)) {
            try {
                $database->beginTransaction();
                $statement = $database->prepare(
                    'INSERT INTO workout_logs (user_id, workout_date, updated_at)
                     VALUES (:user_id, :workout_date, :updated_at)
                     ON CONFLICT(user_id, workout_date) DO UPDATE SET updated_at = excluded.updated_at'
                );
                $statement->execute([
                    'user_id' => $userId,
                    'workout_date' => $workoutDate,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);

                $statement = $database->prepare(
                    'SELECT id FROM workout_logs WHERE user_id = :user_id AND workout_date = :workout_date'
                );
                $statement->execute(['user_id' => $userId, 'workout_date' => $workoutDate]);
                $logId = (int) $statement->fetchColumn();

                $statement = $database->prepare('DELETE FROM workout_sets WHERE log_id = :log_id');
                $statement->execute(['log_id' => $logId]);

                $insertSet = $database->prepare(
                    'INSERT INTO workout_sets
                        (log_id, exercise_key, custom_exercise_id, exercise_order, set_number, weight_kg, reps)
                     VALUES
                        (:log_id, :exercise_key, :custom_exercise_id, :exercise_order, :set_number, :weight_kg, :reps)'
                );
                foreach ($validatedExercises as $exerciseOrder => $exercise) {
                    $customExerciseId = $exercise['custom_exercise_id'];
                    if ($exercise['exercise'] === 'custom' && $customExerciseId === null) {
                        $statement = $database->prepare(
                            'INSERT INTO custom_exercises (user_id, name, created_at)
                             VALUES (:user_id, :name, :created_at)
                             ON CONFLICT(user_id, name) DO NOTHING'
                        );
                        $statement->execute([
                            'user_id' => $userId,
                            'name' => $exercise['custom_name'],
                            'created_at' => gmdate('Y-m-d H:i:s'),
                        ]);
                        $statement = $database->prepare(
                            'SELECT id FROM custom_exercises WHERE user_id = :user_id AND name = :name'
                        );
                        $statement->execute([
                            'user_id' => $userId,
                            'name' => $exercise['custom_name'],
                        ]);
                        $customExerciseId = (int) $statement->fetchColumn();
                    }

                    foreach ($exercise['sets'] as $setIndex => $set) {
                        $insertSet->execute([
                            'log_id' => $logId,
                            'exercise_key' => $exercise['exercise'],
                            'custom_exercise_id' => $customExerciseId,
                            'exercise_order' => $exerciseOrder,
                            'set_number' => $setIndex + 1,
                            'weight_kg' => $set['weight_kg'],
                            'reps' => $set['reps'],
                        ]);
                    }
                }

                $database->commit();
                header('Location: training.php?date=' . rawurlencode($workoutDate) . '&saved=1#daily-log');
                exit;
            } catch (Throwable $exception) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                error_log($exception);
                $errors[] = 'La séance n’a pas pu être enregistrée. Réessaie dans un instant.';
            }
        }
    }
}

$statement = $database->prepare(
    'SELECT id FROM workout_logs WHERE user_id = :user_id AND workout_date = :workout_date'
);
$statement->execute(['user_id' => $userId, 'workout_date' => $workoutDate]);
$logId = $statement->fetchColumn();
$dailySets = [];
$dailyExercises = [];

if ($logId !== false) {
    $statement = $database->prepare(
        'SELECT workout_sets.exercise_key, workout_sets.custom_exercise_id,
                custom_exercises.name AS custom_name, workout_sets.exercise_order,
                workout_sets.set_number, workout_sets.weight_kg, workout_sets.reps
         FROM workout_sets
         LEFT JOIN custom_exercises ON custom_exercises.id = workout_sets.custom_exercise_id
         WHERE workout_sets.log_id = :log_id
         ORDER BY workout_sets.exercise_order, workout_sets.set_number'
    );
    $statement->execute(['log_id' => $logId]);
    $dailySets = $statement->fetchAll();

    foreach ($dailySets as $set) {
        $dailyExercises[$set['exercise_order']] = [
            'key' => $set['exercise_key'],
            'custom_exercise_id' => $set['custom_exercise_id'],
            'custom_name' => $set['custom_name'],
        ];
    }

    if (!$formExercises) {
        foreach ($dailyExercises as $exerciseOrder => $exercise) {
            $selection = $exercise['custom_exercise_id'] !== null
                ? 'custom:' . $exercise['custom_exercise_id']
                : $exercise['key'];
            $formExercises[$exerciseOrder] = [
                'exercise' => $selection,
                'custom_name' => $exercise['custom_name'] ?? '',
                'sets' => [],
            ];
        }
        foreach ($dailySets as $set) {
            $formExercises[$set['exercise_order']]['sets'][] = [
                'weight_kg' => formatWorkoutWeight((float) $set['weight_kg']),
                'reps' => (string) $set['reps'],
            ];
        }
        $formExercises = array_values($formExercises);
    }
}

$workoutVolume = array_sum(array_map(
    static fn(array $set): float => (float) $set['weight_kg'] * (int) $set['reps'],
    $dailySets
));
$formattedWorkoutVolume = formatWorkoutVolume($workoutVolume);

if (!$formExercises) {
    $formExercises = [[
        'exercise' => 'leg_press',
        'custom_name' => '',
        'sets' => [
            ['weight_kg' => '', 'reps' => ''],
            ['weight_kg' => '', 'reps' => ''],
            ['weight_kg' => '', 'reps' => ''],
        ],
    ]];
}

$statement = $database->prepare(
    'SELECT workout_logs.id,
            workout_logs.workout_date,
            COUNT(workout_sets.id) AS set_count,
            COUNT(DISTINCT workout_sets.exercise_order) AS exercise_count
     FROM workout_logs
     LEFT JOIN workout_sets ON workout_sets.log_id = workout_logs.id
     WHERE workout_logs.user_id = :user_id
     GROUP BY workout_logs.id
     ORDER BY workout_logs.workout_date DESC
     LIMIT 7'
);
$statement->execute(['user_id' => $userId]);
$recentWorkouts = $statement->fetchAll();
$recentWorkoutDetails = [];
if ($recentWorkouts) {
    $recentWorkoutIds = array_map(
        static fn(array $workout): int => (int) $workout['id'],
        $recentWorkouts
    );
    $placeholders = implode(',', array_fill(0, count($recentWorkoutIds), '?'));
    $statement = $database->prepare(
        'SELECT workout_logs.id AS log_id,
                workout_sets.exercise_order,
                workout_sets.set_number,
                workout_sets.weight_kg,
                workout_sets.reps,
                workout_sets.exercise_key,
                custom_exercises.name AS custom_name
         FROM workout_logs
         INNER JOIN workout_sets ON workout_sets.log_id = workout_logs.id
         LEFT JOIN custom_exercises ON custom_exercises.id = workout_sets.custom_exercise_id
         WHERE workout_logs.user_id = ? AND workout_logs.id IN (' . $placeholders . ')
         ORDER BY workout_logs.workout_date DESC,
                  workout_sets.exercise_order,
                  workout_sets.set_number'
    );
    $statement->execute(array_merge([$userId], $recentWorkoutIds));
    foreach ($statement->fetchAll() as $set) {
        $logId = (int) $set['log_id'];
        $exerciseOrder = (int) $set['exercise_order'];
        if (!isset($recentWorkoutDetails[$logId][$exerciseOrder])) {
            $recentWorkoutDetails[$logId][$exerciseOrder] = [
                'name' => $set['custom_name'] ?? $exercises[$set['exercise_key']] ?? 'Machine',
                'sets' => [],
            ];
        }
        $recentWorkoutDetails[$logId][$exerciseOrder]['sets'][] = [
            'number' => (int) $set['set_number'],
            'weight_kg' => (float) $set['weight_kg'],
            'reps' => (int) $set['reps'],
        ];
    }

    foreach ($recentWorkouts as &$recentWorkout) {
        $details = array_values($recentWorkoutDetails[(int) $recentWorkout['id']] ?? []);
        $recentWorkout['details'] = $details;
        $recentWorkout['title'] = $details[0]['name'] ?? 'Séance enregistrée';
        $additionalExerciseCount = count($details) - 1;
        if ($additionalExerciseCount > 0) {
            $recentWorkout['title'] .= ' + ' . $additionalExerciseCount
                . ($additionalExerciseCount === 1 ? ' autre' : ' autres');
        }
    }
    unset($recentWorkout);
}
$statement = $database->prepare(
    'SELECT workout_sets.exercise_key, workout_sets.custom_exercise_id,
            custom_exercises.name AS custom_name,
            workout_logs.workout_date,
            MAX(workout_sets.weight_kg) AS top_weight
     FROM workout_sets
     INNER JOIN workout_logs ON workout_logs.id = workout_sets.log_id
     LEFT JOIN custom_exercises ON custom_exercises.id = workout_sets.custom_exercise_id
     WHERE workout_logs.user_id = :user_id
     GROUP BY workout_sets.exercise_key, workout_sets.custom_exercise_id,
              custom_exercises.name, workout_logs.workout_date
     ORDER BY workout_logs.workout_date'
);
$statement->execute(['user_id' => $userId]);
$progressRows = $statement->fetchAll();
$progressByExercise = [];
foreach ($progressRows as $progressRow) {
    $exerciseIdentity = $progressRow['custom_exercise_id'] !== null
        ? 'custom:' . $progressRow['custom_exercise_id']
        : $progressRow['exercise_key'];
    $progressByExercise[$exerciseIdentity][] = $progressRow;
}

$exerciseCharts = [];
foreach ($progressByExercise as $exerciseIdentity => $progressPoints) {
    $progressPoints = array_slice($progressPoints, -12);
    $exerciseCharts[$exerciseIdentity] = [
        'label' => $progressPoints[0]['custom_name'] ?? $exercises[$progressPoints[0]['exercise_key']] ?? 'Machine',
        'points' => $progressPoints,
        'chart' => buildWorkoutChart($progressPoints),
    ];
}
$dateLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $workoutDate)->format('d/m/Y');
$theme = (string) $settings['theme'];
$reducedMotion = (int) $settings['reduced_motion'] === 1;
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>" data-reduced-motion="<?= $reducedMotion ? 'true' : 'false' ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Journal d’entraînement — Picthape</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body class="profile-body training-body">
	<main class="profile-shell">
		<header class="training-header">
			<nav class="training-nav" aria-label="Navigation">
				<a class="training-back" href="dashboard.php">← Mon espace</a>
				<a class="training-community-link" href="community.php">Amis & classement</a>
				<a class="training-community-link" href="settings.php">Paramètres</a>
			</nav>
			<p class="profile-eyebrow">PITCHAPE · SUIVI QUOTIDIEN</p>
			<h1>Ta séance, série après série.</h1>
			<p>Choisis les machines utilisées et note la charge indiquée ainsi que tes répétitions. Tu pourras comparer tes séances au fil du temps.</p>
		</header>

		<?php if ($workoutSaved): ?>
			<p class="profile-notice" role="status">Séance enregistrée pour le <?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?>.</p>
		<?php endif; ?>
		<?php if ($workoutDeleted): ?>
			<p class="profile-notice" role="status">La séance a été supprimée.</p>
		<?php endif; ?>

		<?php if ($errors): ?>
			<div class="profile-errors" role="alert">
				<?php foreach ($errors as $error): ?>
					<p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<section class="workout-card" id="daily-log" aria-labelledby="daily-title">
			<div class="workout-heading">
				<div>
					<p class="profile-step">MON JOURNAL</p>
					<h2 id="daily-title">Séance du <?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?></h2>
				</div>
				<span class="workout-date-badge" aria-hidden="true">●</span>
			</div>

			<?php if ($dailySets): ?>
				<div class="workout-stats" aria-label="Résumé de la séance">
					<div><strong><?= count($dailySets) ?></strong><span>séries</span></div>
					<div><strong><?= count($dailyExercises) ?></strong><span>machines</span></div>
					<div><strong><?= array_sum(array_column($dailySets, 'reps')) ?></strong><span>répétitions</span></div>
					<div class="workout-volume-stat"><strong><?= htmlspecialchars($formattedWorkoutVolume, ENT_QUOTES, 'UTF-8') ?> kg</strong><span>volume estimé</span></div>
				</div>
				<p class="workout-volume-note">Volume = charge × répétitions, additionnées sur toutes les séries.</p>
				<div class="saved-workout">
					<h3>Ce que tu as fait</h3>
					<?php foreach ($dailyExercises as $exerciseOrder => $exercise): ?>
						<div class="saved-exercise">
							<strong><?= htmlspecialchars($exercise['custom_name'] ?? $exercises[$exercise['key']] ?? 'Machine', ENT_QUOTES, 'UTF-8') ?></strong>
							<p>
								<?php foreach ($dailySets as $set): ?>
									<?php if ((int) $set['exercise_order'] === (int) $exerciseOrder): ?>
										<span>Série <?= (int) $set['set_number'] ?> · <?= htmlspecialchars(formatWorkoutWeight((float) $set['weight_kg']), ENT_QUOTES, 'UTF-8') ?> kg × <?= (int) $set['reps'] ?> reps</span>
									<?php endif; ?>
								<?php endforeach; ?>
							</p>
						</div>
					<?php endforeach; ?>
				</div>
			<?php else: ?>
				<p class="workout-empty">Pas encore de série enregistrée pour cette date. Ta prochaine séance commence ici.</p>
			<?php endif; ?>

			<form method="get" class="workout-date-form">
				<label for="workout-date-filter">Voir ou modifier une autre journée</label>
				<div>
					<input id="workout-date-filter" name="date" type="date" value="<?= htmlspecialchars($workoutDate, ENT_QUOTES, 'UTF-8') ?>" max="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required>
					<button type="submit" class="workout-small-button">Afficher</button>
				</div>
			</form>

			<form method="post" class="workout-form" id="workout-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<input type="hidden" name="workout_date" value="<?= htmlspecialchars($workoutDate, ENT_QUOTES, 'UTF-8') ?>">
				<div class="workout-form-top">
					<div>
						<h3><?= $dailySets ? 'Modifier cette séance' : 'Ajouter tes exercices' ?></h3>
						<p>Pour chaque série, note la charge en kg et le nombre de répétitions.</p>
					</div>
					<button class="add-exercise-button" id="add-exercise" type="button">+ Ajouter une machine</button>
				</div>

				<div class="exercise-list" id="exercise-list">
					<?php foreach ($formExercises as $exerciseIndex => $exerciseForm): ?>
						<?php
						$selectedImage = machineIllustration($exerciseForm['exercise'], $machineImages);
						$isNewCustom = $exerciseForm['exercise'] === 'custom:new';
						?>
						<fieldset class="exercise-card" data-exercise-index="<?= (int) $exerciseIndex ?>" data-next-set-index="<?= count($exerciseForm['sets']) ?>">
							<legend>Exercice <?= (int) $exerciseIndex + 1 ?></legend>
							<button type="button" class="remove-exercise-button" aria-label="Supprimer cet exercice">Retirer</button>
							<div class="exercise-machine-visual">
								<img class="exercise-machine-image" src="<?= htmlspecialchars($selectedImage, ENT_QUOTES, 'UTF-8') ?>" alt="">
								<span>Illustration de la machine</span>
							</div>
							<label class="machine-label" for="exercise-<?= (int) $exerciseIndex ?>">Machine</label>
							<select id="exercise-<?= (int) $exerciseIndex ?>" name="exercises[<?= (int) $exerciseIndex ?>][exercise]" required>
								<?php foreach ($exercises as $exerciseKey => $exerciseLabel): ?>
									<?php if ($exerciseKey !== 'other_machine' || $exerciseForm['exercise'] === 'other_machine'): ?>
										<option value="<?= htmlspecialchars($exerciseKey, ENT_QUOTES, 'UTF-8') ?>" data-image="<?= htmlspecialchars($machineImages[$exerciseKey] ?? 'machine-custom.svg', ENT_QUOTES, 'UTF-8') ?>" <?= $exerciseForm['exercise'] === $exerciseKey ? 'selected' : '' ?>><?= htmlspecialchars($exerciseLabel, ENT_QUOTES, 'UTF-8') ?></option>
									<?php endif; ?>
								<?php endforeach; ?>
								<?php if ($customExercises): ?>
									<optgroup label="Mes machines enregistrées">
										<?php foreach ($customExercises as $customExercise): ?>
											<option value="custom:<?= (int) $customExercise['id'] ?>" data-image="machine-custom.svg" <?= $exerciseForm['exercise'] === 'custom:' . $customExercise['id'] ? 'selected' : '' ?>><?= htmlspecialchars($customExercise['name'], ENT_QUOTES, 'UTF-8') ?></option>
										<?php endforeach; ?>
									</optgroup>
								<?php endif; ?>
								<option value="custom:new" data-image="machine-custom.svg" <?= $isNewCustom ? 'selected' : '' ?>>+ Ajouter ma propre machine…</option>
							</select>
							<div class="custom-exercise-field" <?= $isNewCustom ? '' : 'hidden' ?>>
								<label for="custom-name-<?= (int) $exerciseIndex ?>">Nom de la machine ou de l’exercice</label>
								<input id="custom-name-<?= (int) $exerciseIndex ?>" name="exercises[<?= (int) $exerciseIndex ?>][custom_name]" type="text" maxlength="60" value="<?= htmlspecialchars($exerciseForm['custom_name'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex. Presse à mollets" <?= $isNewCustom ? 'required' : '' ?>>
								<p>Il sera enregistré dans ta liste pour tes prochaines séances.</p>
							</div>
							<div class="set-list">
								<?php foreach ($exerciseForm['sets'] as $setIndex => $set): ?>
									<div class="set-row">
										<span class="set-number">Série <?= (int) $setIndex + 1 ?></span>
										<label>Charge
											<span class="set-input-unit"><input name="exercises[<?= (int) $exerciseIndex ?>][sets][<?= (int) $setIndex ?>][weight_kg]" type="number" min="0" max="1000" step="0.5" value="<?= htmlspecialchars($set['weight_kg'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex. 25" required><span>kg</span></span>
										</label>
										<label>Répétitions
											<input name="exercises[<?= (int) $exerciseIndex ?>][sets][<?= (int) $setIndex ?>][reps]" type="number" min="1" max="200" step="1" value="<?= htmlspecialchars($set['reps'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex. 10" required>
										</label>
										<button type="button" class="remove-set-button" aria-label="Supprimer cette série">×</button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" class="add-set-button">+ Ajouter une série</button>
						</fieldset>
					<?php endforeach; ?>
				</div>

				<p class="workout-tip">Commence avec une charge facile à contrôler. Si tu ne connais pas une machine, demande une démonstration à l’équipe du club.</p>
				<button type="submit" class="workout-save-button">Enregistrer ma séance</button>
			</form>
		</section>

		<section class="workout-history" id="workout-history" aria-labelledby="history-title">
			<div class="workout-section-heading">
				<div>
					<p class="profile-step">RÉGULARITÉ</p>
					<h2 id="history-title">Historique des séances</h2>
				</div>
				<span class="history-spark" aria-hidden="true">✦</span>
			</div>
			<?php if ($recentWorkouts): ?>
				<div class="history-list">
					<?php foreach ($recentWorkouts as $recentWorkout): ?>
						<details class="history-entry">
							<summary class="history-item">
								<time datetime="<?= htmlspecialchars($recentWorkout['workout_date'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(DateTimeImmutable::createFromFormat('!Y-m-d', $recentWorkout['workout_date'])->format('d/m/Y'), ENT_QUOTES, 'UTF-8') ?></time>
								<span class="history-session-title">
									<strong><?= htmlspecialchars($recentWorkout['title'], ENT_QUOTES, 'UTF-8') ?></strong>
									<span><?= (int) $recentWorkout['exercise_count'] ?> machine<?= (int) $recentWorkout['exercise_count'] === 1 ? '' : 's' ?> · <?= (int) $recentWorkout['set_count'] ?> série<?= (int) $recentWorkout['set_count'] === 1 ? '' : 's' ?></span>
								</span>
								<span class="history-toggle" aria-hidden="true">⌄</span>
							</summary>
							<form method="post" class="history-delete-form" data-confirm="Supprimer cette séance et toutes ses séries ? Cette action est définitive.">
								<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
								<input type="hidden" name="action" value="delete_workout">
								<input type="hidden" name="workout_date" value="<?= htmlspecialchars($recentWorkout['workout_date'], ENT_QUOTES, 'UTF-8') ?>">
								<button type="submit" class="history-delete-button" aria-label="Supprimer la séance du <?= htmlspecialchars(DateTimeImmutable::createFromFormat('!Y-m-d', $recentWorkout['workout_date'])->format('d/m/Y'), ENT_QUOTES, 'UTF-8') ?>" title="Supprimer cette séance">
									<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
										<path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5"></path>
									</svg>
								</button>
							</form>
							<div class="history-details">
								<?php if ($recentWorkout['details']): ?>
									<?php foreach ($recentWorkout['details'] as $exerciseDetail): ?>
										<div class="history-exercise">
											<strong><?= htmlspecialchars($exerciseDetail['name'], ENT_QUOTES, 'UTF-8') ?></strong>
											<ul>
												<?php foreach ($exerciseDetail['sets'] as $set): ?>
													<li>Série <?= (int) $set['number'] ?> · <?= htmlspecialchars(formatWorkoutWeight($set['weight_kg']), ENT_QUOTES, 'UTF-8') ?> kg × <?= (int) $set['reps'] ?> répétitions</li>
												<?php endforeach; ?>
											</ul>
										</div>
									<?php endforeach; ?>
								<?php else: ?>
									<p class="workout-empty">Aucune série détaillée pour cette séance.</p>
								<?php endif; ?>
								<a class="history-edit-link" href="training.php?date=<?= rawurlencode($recentWorkout['workout_date']) ?>#daily-log">Ouvrir ou modifier cette séance <span aria-hidden="true">→</span></a>
							</div>
						</details>
					<?php endforeach; ?>
				</div>
			<?php else: ?>
				<p class="workout-empty">Tes journées enregistrées apparaîtront ici. Chaque séance compte.</p>
			<?php endif; ?>
		</section>

		<section class="exercise-progress" aria-labelledby="progress-title">
			<div class="workout-section-heading">
				<div>
					<p class="profile-step">ÉVOLUTION</p>
					<h2 id="progress-title">Tes progrès par machine</h2>
				</div>
				<span class="history-spark" aria-hidden="true">↗</span>
			</div>
			<p class="progress-intro">Chaque point montre la charge la plus élevée que tu as notée sur cette machine, séance par séance.</p>
			<?php if ($exerciseCharts): ?>
				<div class="progress-grid">
					<?php foreach ($exerciseCharts as $exerciseKey => $exerciseChart): ?>
						<article class="progress-card">
							<div class="progress-card-heading">
								<div>
									<h3><?= htmlspecialchars($exerciseChart['label'], ENT_QUOTES, 'UTF-8') ?></h3>
									<p><?= count($exerciseChart['points']) ?> séance<?= count($exerciseChart['points']) > 1 ? 's' : '' ?> affichée<?= count($exerciseChart['points']) > 1 ? 's' : '' ?></p>
								</div>
								<span class="progress-current"><?= htmlspecialchars($exerciseChart['chart']['points'][count($exerciseChart['chart']['points']) - 1]['weight'], ENT_QUOTES, 'UTF-8') ?> kg</span>
							</div>
							<div class="chart-scroll">
								<svg class="progress-chart" viewBox="0 0 540 210" role="img" aria-labelledby="chart-title-<?= htmlspecialchars($exerciseKey, ENT_QUOTES, 'UTF-8') ?>">
									<title id="chart-title-<?= htmlspecialchars($exerciseKey, ENT_QUOTES, 'UTF-8') ?>">Évolution de la charge sur <?= htmlspecialchars($exerciseChart['label'], ENT_QUOTES, 'UTF-8') ?></title>
									<?php foreach ($exerciseChart['chart']['ticks'] as $tick): ?>
										<line class="chart-grid-line" x1="48" y1="<?= htmlspecialchars($tick['y'], ENT_QUOTES, 'UTF-8') ?>" x2="522" y2="<?= htmlspecialchars($tick['y'], ENT_QUOTES, 'UTF-8') ?>"></line>
										<text class="chart-axis-label" x="40" y="<?= htmlspecialchars((string) ((float) $tick['y'] + 4), ENT_QUOTES, 'UTF-8') ?>" text-anchor="end"><?= htmlspecialchars($tick['value'], ENT_QUOTES, 'UTF-8') ?></text>
									<?php endforeach; ?>
									<path class="chart-line" d="<?= htmlspecialchars($exerciseChart['chart']['path'], ENT_QUOTES, 'UTF-8') ?>"></path>
									<?php foreach ($exerciseChart['chart']['points'] as $point): ?>
										<circle class="chart-point" cx="<?= htmlspecialchars($point['x'], ENT_QUOTES, 'UTF-8') ?>" cy="<?= htmlspecialchars($point['y'], ENT_QUOTES, 'UTF-8') ?>" r="5">
											<title><?= htmlspecialchars($point['date'] . ' · ' . $point['weight'] . ' kg', ENT_QUOTES, 'UTF-8') ?></title>
										</circle>
									<?php endforeach; ?>
									<?php foreach ($exerciseChart['chart']['date_labels'] as $dateLabelItem): ?>
										<text class="chart-date-label" x="<?= htmlspecialchars($dateLabelItem['x'], ENT_QUOTES, 'UTF-8') ?>" y="198" text-anchor="middle"><?= htmlspecialchars($dateLabelItem['date'], ENT_QUOTES, 'UTF-8') ?></text>
									<?php endforeach; ?>
								</svg>
							</div>
							<?php if (count($exerciseChart['points']) < 2): ?>
								<p class="progress-note">Enregistre une autre séance sur cette machine pour voir la courbe évoluer.</p>
							<?php endif; ?>
						</article>
					<?php endforeach; ?>
				</div>
			<?php else: ?>
				<p class="workout-empty">Enregistre quelques séances pour voir apparaître une courbe pour chaque machine.</p>
			<?php endif; ?>
		</section>

		<footer class="profile-footer">
			<p>La technique et le confort avant la charge.</p>
			<a href="dashboard.php">Retour au programme</a>
		</footer>
	</main>

	<template id="exercise-template">
		<fieldset class="exercise-card" data-exercise-index="__EXERCISE_INDEX__" data-next-set-index="0">
			<legend>Exercice</legend>
			<button type="button" class="remove-exercise-button" aria-label="Supprimer cet exercice">Retirer</button>
			<div class="exercise-machine-visual">
				<img class="exercise-machine-image" src="machine-legs.svg" alt="">
				<span>Illustration de la machine</span>
			</div>
			<label class="machine-label" for="exercise-__EXERCISE_INDEX__">Machine</label>
			<select id="exercise-__EXERCISE_INDEX__" name="exercises[__EXERCISE_INDEX__][exercise]" required>
				<?php foreach ($exercises as $exerciseKey => $exerciseLabel): ?>
					<?php if ($exerciseKey !== 'other_machine'): ?>
						<option value="<?= htmlspecialchars($exerciseKey, ENT_QUOTES, 'UTF-8') ?>" data-image="<?= htmlspecialchars($machineImages[$exerciseKey] ?? 'machine-custom.svg', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($exerciseLabel, ENT_QUOTES, 'UTF-8') ?></option>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ($customExercises): ?>
					<optgroup label="Mes machines enregistrées">
						<?php foreach ($customExercises as $customExercise): ?>
							<option value="custom:<?= (int) $customExercise['id'] ?>" data-image="machine-custom.svg"><?= htmlspecialchars($customExercise['name'], ENT_QUOTES, 'UTF-8') ?></option>
						<?php endforeach; ?>
					</optgroup>
				<?php endif; ?>
				<option value="custom:new" data-image="machine-custom.svg">+ Ajouter ma propre machine…</option>
			</select>
			<div class="custom-exercise-field" hidden>
				<label for="custom-name-__EXERCISE_INDEX__">Nom de la machine ou de l’exercice</label>
				<input id="custom-name-__EXERCISE_INDEX__" name="exercises[__EXERCISE_INDEX__][custom_name]" type="text" maxlength="60" placeholder="Ex. Presse à mollets">
				<p>Il sera enregistré dans ta liste pour tes prochaines séances.</p>
			</div>
			<div class="set-list"></div>
			<button type="button" class="add-set-button">+ Ajouter une série</button>
		</fieldset>
	</template>

	<template id="set-template">
		<div class="set-row">
			<span class="set-number">Série __SET_NUMBER__</span>
			<label>Charge
				<span class="set-input-unit"><input name="exercises[__EXERCISE_INDEX__][sets][__SET_INDEX__][weight_kg]" type="number" min="0" max="1000" step="0.5" placeholder="Ex. 25" required><span>kg</span></span>
			</label>
			<label>Répétitions
				<input name="exercises[__EXERCISE_INDEX__][sets][__SET_INDEX__][reps]" type="number" min="1" max="200" step="1" placeholder="Ex. 10" required>
			</label>
			<button type="button" class="remove-set-button" aria-label="Supprimer cette série">×</button>
		</div>
	</template>

	<script>
		const exerciseList = document.querySelector('#exercise-list');
		const exerciseTemplate = document.querySelector('#exercise-template').innerHTML;
		const setTemplate = document.querySelector('#set-template').innerHTML;
		let nextExerciseIndex = exerciseList.querySelectorAll('.exercise-card').length;

		document.querySelectorAll('.history-delete-form').forEach(deleteForm => {
			deleteForm.addEventListener('submit', event => {
				if (!window.confirm(deleteForm.dataset.confirm)) {
					event.preventDefault();
				}
			});
		});

		function updateMachineCard(card) {
			const select = card.querySelector('select');
			const option = select.selectedOptions[0];
			const customField = card.querySelector('.custom-exercise-field');
			const customName = customField.querySelector('input');
			card.querySelector('.exercise-machine-image').src = option.dataset.image || 'machine-custom.svg';
			customField.hidden = select.value !== 'custom:new';
			customName.required = select.value === 'custom:new';
		}

		function updateExerciseCards() {
			const cards = [...exerciseList.querySelectorAll('.exercise-card')];
			cards.forEach((card, index) => {
				card.querySelector('legend').textContent = `Exercice ${index + 1}`;
				card.querySelector('.remove-exercise-button').disabled = cards.length === 1;
				updateMachineCard(card);
				updateSets(card);
			});
			document.querySelector('#add-exercise').disabled = cards.length >= 12;
		}

		function updateSets(card) {
			const rows = [...card.querySelectorAll('.set-row')];
			rows.forEach((row, index) => {
				row.querySelector('.set-number').textContent = `Série ${index + 1}`;
				row.querySelector('.remove-set-button').disabled = rows.length === 1;
			});
			card.querySelector('.add-set-button').disabled = rows.length >= 12;
		}

		function addSet(card) {
			const setIndex = Number(card.dataset.nextSetIndex);
			if (card.querySelectorAll('.set-row').length >= 12) return;
			const markup = setTemplate
				.replace(/__EXERCISE_INDEX__/g, card.dataset.exerciseIndex)
				.replace(/__SET_INDEX__/g, String(setIndex))
				.replace(/__SET_NUMBER__/g, String(card.querySelectorAll('.set-row').length + 1));
			card.querySelector('.set-list').insertAdjacentHTML('beforeend', markup);
			card.dataset.nextSetIndex = String(setIndex + 1);
			updateSets(card);
		}

		exerciseList.addEventListener('click', event => {
			const button = event.target.closest('button');
			if (!button) return;
			const card = button.closest('.exercise-card');

			if (button.classList.contains('add-set-button')) addSet(card);
			if (button.classList.contains('remove-set-button')) {
				button.closest('.set-row').remove();
				updateSets(card);
			}
			if (button.classList.contains('remove-exercise-button')) {
				card.remove();
				updateExerciseCards();
			}
		});

		exerciseList.addEventListener('change', event => {
			if (event.target.matches('select[name$="[exercise]"]')) {
				updateMachineCard(event.target.closest('.exercise-card'));
			}
		});

		document.querySelector('#add-exercise').addEventListener('click', () => {
			if (exerciseList.querySelectorAll('.exercise-card').length >= 12) return;
			const markup = exerciseTemplate.replace(/__EXERCISE_INDEX__/g, String(nextExerciseIndex++));
			exerciseList.insertAdjacentHTML('beforeend', markup);
			const card = exerciseList.lastElementChild;
			addSet(card);
			addSet(card);
			addSet(card);
			updateExerciseCards();
		});

		updateExerciseCards();
	</script>
</body>
</html>
