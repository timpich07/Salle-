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

$userId = (int) $_SESSION['user_id'];
$name = (string) $_SESSION['user_name'];
$goals = [
    'lose_weight' => 'Perdre du poids progressivement',
    'build_muscle' => 'Développer ma force et mes muscles',
    'improve_endurance' => 'Améliorer mon endurance',
    'get_fit' => 'Me sentir plus en forme au quotidien',
    'build_habit' => 'Installer une routine régulière',
    'other' => 'Autre objectif',
];
$errors = [];
$height = '';
$weight = '';
$goal = '';
$goalDetails = '';
$saved = isset($_GET['saved']) && $_GET['saved'] === '1';

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$database = database();
requireActiveAccount($database, $userId);
$isAdmin = isAdmin($database, $userId);
$settings = getUserSettings($database, $userId);
$statement = $database->prepare('SELECT username FROM users WHERE id = :user_id');
$statement->execute(['user_id' => $userId]);
$username = (string) $statement->fetchColumn();
$weekStart = new DateTimeImmutable('monday this week');
$weekEnd = $weekStart->modify('+6 days');
$statement = $database->prepare(
    'SELECT COUNT(DISTINCT workout_date)
     FROM workout_logs
     WHERE user_id = :user_id AND workout_date BETWEEN :week_start AND :week_end'
);
$statement->execute([
    'user_id' => $userId,
    'week_start' => $weekStart->format('Y-m-d'),
    'week_end' => $weekEnd->format('Y-m-d'),
]);
$weeklyWorkoutCount = (int) $statement->fetchColumn();
$weeklyGoal = (int) $settings['weekly_goal'];
$weeklyGoalProgress = min(100, (int) round($weeklyWorkoutCount / $weeklyGoal * 100));
$statement = $database->prepare('SELECT * FROM user_profiles WHERE user_id = :user_id');
$statement->execute(['user_id' => $userId]);
$profile = $statement->fetch() ?: null;

if ($profile) {
    $height = (string) $profile['height_cm'];
    $weight = (string) $profile['weight_kg'];
    $goal = (string) $profile['goal'];
    $goalDetails = (string) $profile['goal_details'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $errors[] = 'La page a expiré. Recharge-la puis réessaie.';
    } else {
        $height = trim((string) ($_POST['height_cm'] ?? ''));
        $weight = trim((string) ($_POST['weight_kg'] ?? ''));
        $goal = (string) ($_POST['goal'] ?? '');
        $goalDetails = trim((string) ($_POST['goal_details'] ?? ''));

        $heightValue = filter_var($height, FILTER_VALIDATE_INT);
        $weightValue = filter_var($weight, FILTER_VALIDATE_FLOAT);

        if ($heightValue === false || $heightValue < 100 || $heightValue > 250) {
            $errors[] = 'Indique une taille comprise entre 100 et 250 cm.';
        }
        if ($weightValue === false || $weightValue < 25 || $weightValue > 300) {
            $errors[] = 'Indique un poids compris entre 25 et 300 kg.';
        }
        if (!array_key_exists($goal, $goals)) {
            $errors[] = 'Choisis un objectif dans la liste.';
        }
        if (strlen($goalDetails) > 1000) {
            $errors[] = 'Le complément ne peut pas dépasser 1 000 caractères.';
        }

        if (!$errors) {
            $statement = $database->prepare(
                'INSERT INTO user_profiles (user_id, height_cm, weight_kg, goal, goal_details, updated_at)
                 VALUES (:user_id, :height_cm, :weight_kg, :goal, :goal_details, :updated_at)
                 ON CONFLICT(user_id) DO UPDATE SET
                    height_cm = excluded.height_cm,
                    weight_kg = excluded.weight_kg,
                    goal = excluded.goal,
                    goal_details = excluded.goal_details,
                    updated_at = excluded.updated_at'
            );
            $statement->execute([
                'user_id' => $userId,
                'height_cm' => $heightValue,
                'weight_kg' => $weightValue,
                'goal' => $goal,
                'goal_details' => $goalDetails,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

            header('Location: dashboard.php?saved=1');
            exit;
        }
    }
}

$escapedName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$theme = (string) $settings['theme'];
$reducedMotion = (int) $settings['reduced_motion'] === 1;
$escapedDetails = htmlspecialchars($goalDetails, ENT_QUOTES, 'UTF-8');
$savedGoal = $profile && isset($goals[$profile['goal']]) ? $goals[$profile['goal']] : '';
$programs = [
    'lose_weight' => [
        'title' => 'Bouger avec régularité',
        'intro' => 'Un départ doux qui mise sur la marche et des mouvements simples, sans régime strict ni objectif de poids imposé.',
        'sessions' => [
            ['name' => 'Marche active', 'time' => '20 à 30 min', 'detail' => 'Marche à un rythme où tu peux encore parler. Ralentis ou écourte si besoin.'],
            ['name' => 'Renforcement doux', 'time' => '15 à 20 min', 'detail' => '1 à 2 tours tranquilles : assis-debout sur une chaise, pompes au mur et pont fessier. Repose-toi entre les mouvements.'],
            ['name' => 'Sortie plaisir', 'time' => '20 min', 'detail' => 'Choisis une balade, du vélo facile ou une activité que tu aimes.'],
        ],
        'food_focus' => 'Cherche la régularité plutôt que la restriction : ajoute des légumes ou des fruits, une source de protéines et un aliment rassasiant à tes repas. Pas besoin de supprimer un groupe d’aliments.',
        'meals' => [
            ['moment' => 'Matin', 'idea' => 'Yaourt ou alternative végétale, flocons d’avoine et fruit.'],
            ['moment' => 'Midi', 'idea' => 'Lentilles, riz ou pain complet, légumes et une sauce que tu apprécies.'],
            ['moment' => 'Soir', 'idea' => 'Omelette ou tofu, pommes de terre et légumes de saison.'],
        ],
    ],
    'build_muscle' => [
        'title' => 'Construire ta force pas à pas',
        'intro' => 'Deux séances de renforcement non consécutives pour apprendre les mouvements et progresser sans chercher l’épuisement.',
        'sessions' => [
            ['name' => 'Renforcement A', 'time' => '20 à 25 min', 'detail' => '1 à 2 séries confortables : assis-debout, pompes au mur, pont fessier et tirage avec élastique si tu en as un.'],
            ['name' => 'Récupération active', 'time' => '15 à 20 min', 'detail' => 'Marche facile ou mobilité douce. Laisse au moins un jour de repos entre les séances de renforcement.'],
            ['name' => 'Renforcement B', 'time' => '20 à 25 min', 'detail' => 'Répète les mouvements maîtrisés. Arrête chaque série avant que ta technique se dégrade.'],
        ],
        'food_focus' => 'À tes repas, associe une source de protéines, un féculent et des fruits ou légumes. Bois selon ta soif ; les compléments ne sont pas indispensables pour débuter.',
        'meals' => [
            ['moment' => 'Matin', 'idea' => 'Pain complet, œufs ou houmous, et un fruit.'],
            ['moment' => 'Midi', 'idea' => 'Poulet, tofu ou haricots, avec riz et légumes.'],
            ['moment' => 'Après séance', 'idea' => 'Yaourt et fruit, ou tartine de beurre de cacahuète si cela te convient.'],
        ],
    ],
    'improve_endurance' => [
        'title' => 'Développer ton endurance progressivement',
        'intro' => 'Des sorties faciles avec quelques variations de rythme, en gardant une intensité où tu peux parler.',
        'sessions' => [
            ['name' => 'Intervalles faciles', 'time' => '20 min', 'detail' => '5 min tranquilles, puis 5 fois : 1 min un peu plus vive et 2 min lentes. Termine par quelques minutes faciles.'],
            ['name' => 'Sortie régulière', 'time' => '20 à 30 min', 'detail' => 'Marche rapide, vélo ou nage à une allure confortable. Tu dois pouvoir tenir une conversation.'],
            ['name' => 'Option plaisir', 'time' => '15 à 20 min', 'detail' => 'Refais une sortie facile ou choisis une activité différente, seulement si tu te sens bien.'],
        ],
        'food_focus' => 'Garde des repas réguliers et variés. Un fruit et un féculent avant une sortie peuvent être pratiques ; après, prends simplement un repas ou une collation habituelle et bois selon ta soif.',
        'meals' => [
            ['moment' => 'Avant de bouger', 'idea' => 'Une banane ou une tartine, si tu as faim.'],
            ['moment' => 'Midi', 'idea' => 'Pâtes ou pommes de terre, légumes et pois chiches, œufs ou poisson.'],
            ['moment' => 'Soir', 'idea' => 'Soupe de légumes, pain et fromage frais ou alternative végétale.'],
        ],
    ],
    'get_fit' => [
        'title' => 'Retrouver de l’énergie au quotidien',
        'intro' => 'Un mélange équilibré de marche, mouvements de renforcement et récupération pour te sentir plus en forme.',
        'sessions' => [
            ['name' => 'Marche tonique', 'time' => '20 min', 'detail' => 'Choisis un parcours agréable et accélère seulement si tu te sens à l’aise.'],
            ['name' => 'Circuit facile', 'time' => '15 à 20 min', 'detail' => '1 à 2 tours : assis-debout, pompes au mur, montée de genoux douce et étirement confortable.'],
            ['name' => 'Mobilité ou balade', 'time' => '10 à 20 min', 'detail' => 'Une séance légère compte aussi. Garde des jours de repos entre les activités.'],
        ],
        'food_focus' => 'Vise des repas simples et variés : légumes ou fruits, féculents, protéines et une boisson. La régularité et le plaisir comptent davantage qu’un menu parfait.',
        'meals' => [
            ['moment' => 'Matin', 'idea' => 'Porridge ou tartines, avec un fruit et du yaourt.'],
            ['moment' => 'Midi', 'idea' => 'Bol de quinoa ou semoule, légumes et pois chiches ou poulet.'],
            ['moment' => 'Soir', 'idea' => 'Poisson, tofu ou haricots, avec légumes et pain ou pommes de terre.'],
        ],
    ],
    'build_habit' => [
        'title' => 'Installer une routine qui tient',
        'intro' => 'Le meilleur programme est celui que tu peux refaire. Commence petit et choisis des moments faciles à garder.',
        'sessions' => [
            ['name' => 'Petit départ', 'time' => '10 min', 'detail' => 'Marche, danse ou mobilité. Choisis une activité qui te plaît et arrête-toi en gardant de l’énergie.'],
            ['name' => 'Rendez-vous actif', 'time' => '10 à 15 min', 'detail' => 'À un autre moment de la semaine, répète la même activité ou essaie un circuit doux.'],
            ['name' => 'Moment bonus', 'time' => 'Selon ton envie', 'detail' => 'Une troisième activité est facultative. Le repos fait partie de la routine.'],
        ],
        'food_focus' => 'Pas besoin de tout changer en même temps. Choisis une habitude facile : garder une bouteille d’eau à portée de main, ajouter un fruit ou préparer un repas simple.',
        'meals' => [
            ['moment' => 'Petit-déjeuner', 'idea' => 'Un fruit et un yaourt, ou du pain avec une garniture que tu aimes.'],
            ['moment' => 'Déjeuner', 'idea' => 'Un féculent, des légumes et une protéine — frais, surgelés ou en conserve.'],
            ['moment' => 'Dîner', 'idea' => 'Une soupe ou des légumes, avec du pain et des œufs, du tofu ou des haricots.'],
        ],
    ],
    'other' => [
        'title' => 'Un programme à ton rythme',
        'intro' => 'Comme ton objectif est personnel, voici une base équilibrée à adapter à l’activité qui te motive le plus.',
        'sessions' => [
            ['name' => 'Activité au choix', 'time' => '15 à 20 min', 'detail' => 'Marche, vélo, danse ou autre activité confortable. Commence à une allure facile.'],
            ['name' => 'Mouvements doux', 'time' => '15 min', 'detail' => 'Essaie assis-debout, pompes au mur et mobilité, sans douleur et avec des pauses.'],
            ['name' => 'Répétition facultative', 'time' => 'Selon ton envie', 'detail' => 'Refais ce que tu as préféré, ou prends un jour de repos.'],
        ],
        'food_focus' => 'Garde une alimentation variée et souple. Une assiette peut réunir légumes ou fruits, féculents et une source de protéines, selon tes goûts et tes habitudes.',
        'meals' => [
            ['moment' => 'Matin', 'idea' => 'Pain ou céréales, un fruit et une source de protéines au choix.'],
            ['moment' => 'Midi', 'idea' => 'Un plat maison simple avec légumes, féculents et œufs, légumineuses ou viande.'],
            ['moment' => 'Soir', 'idea' => 'Un repas facile que tu apprécies, avec plusieurs familles d’aliments.'],
        ],
    ],
];
$program = $programs[$goal] ?? $programs['other'];
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>" data-reduced-motion="<?= $reducedMotion ? 'true' : 'false' ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Ton espace — Picthape</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body class="profile-body">
	<main class="profile-shell">
		<header class="profile-header">
			<p class="profile-eyebrow">PITCHAPE · TON ESPACE</p>
			<h1>Bienvenue, <?= $escapedName ?> !</h1>
			<p class="profile-handle">Ton pseudo : <strong>@<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?></strong> · partage-le pour qu’on te trouve.</p>
			<p>On va préparer un accompagnement qui te ressemble. Quelques informations nous aideront à personnaliser ton profil.</p>
			<nav class="dashboard-quick-links" aria-label="Raccourcis">
				<a href="training.php">Mon journal</a>
				<a href="community.php">Amis & défis</a>
				<a href="settings.php">Paramètres</a>
				<?php if ($isAdmin): ?>
					<a href="admin.php">Administration</a>
				<?php endif; ?>
			</nav>
		</header>

		<?php if ($saved): ?>
			<p class="profile-notice" role="status">Ton profil a bien été enregistré. Tu peux le modifier quand tu veux.</p>
		<?php endif; ?>

		<?php if ($errors): ?>
			<div class="profile-errors" role="alert">
				<?php foreach ($errors as $error): ?>
					<p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<section class="weekly-goal-card" aria-label="Objectif de la semaine">
			<div class="weekly-goal-copy">
				<p class="profile-step">TON RYTHME</p>
				<h2>Cette semaine</h2>
				<p><?= $weeklyWorkoutCount ?> / <?= $weeklyGoal ?> séance<?= $weeklyGoal === 1 ? '' : 's' ?> vers ton objectif</p>
			</div>
			<div class="weekly-goal-progress" role="progressbar" aria-label="Progression de l’objectif hebdomadaire" aria-valuemin="0" aria-valuemax="<?= $weeklyGoal ?>" aria-valuenow="<?= min($weeklyWorkoutCount, $weeklyGoal) ?>">
				<span style="width: <?= $weeklyGoalProgress ?>%"></span>
			</div>
			<a href="settings.php">Modifier l’objectif</a>
		</section>

		<?php if ($profile): ?>
			<section class="profile-summary" aria-label="Résumé de ton profil">
				<div><span>Taille</span><strong><?= htmlspecialchars($height, ENT_QUOTES, 'UTF-8') ?> cm</strong></div>
				<div><span>Poids</span><strong><?= htmlspecialchars($weight, ENT_QUOTES, 'UTF-8') ?> kg</strong></div>
				<div class="profile-summary-goal"><span>Objectif</span><strong><?= htmlspecialchars($savedGoal, ENT_QUOTES, 'UTF-8') ?></strong></div>
			</section>

			<section class="program-hero" aria-labelledby="program-title">
				<div class="program-hero-copy">
					<p class="profile-step">TON PROGRAMME DE DÉPART</p>
					<h2 id="program-title"><?= htmlspecialchars($program['title'], ENT_QUOTES, 'UTF-8') ?></h2>
					<p><?= htmlspecialchars($program['intro'], ENT_QUOTES, 'UTF-8') ?></p>
					<p class="program-goal">Ton cap : <strong><?= htmlspecialchars($savedGoal, ENT_QUOTES, 'UTF-8') ?></strong></p>
					<?php if ($escapedDetails !== ''): ?>
						<p class="program-personal-note">Ton mot à toi : « <?= $escapedDetails ?> »</p>
					<?php endif; ?>
				</div>
				<div class="program-art" aria-hidden="true">
					<svg viewBox="0 0 220 190" role="presentation">
						<circle class="art-disc" cx="113" cy="96" r="73"></circle>
						<circle class="art-orbit" cx="113" cy="96" r="86"></circle>
						<circle class="art-spark" cx="38" cy="56" r="5"></circle>
						<circle class="art-spark art-spark-two" cx="184" cy="130" r="4"></circle>
						<circle class="art-head" cx="117" cy="54" r="12"></circle>
						<path class="art-body" d="M113 70 C101 76 97 91 103 104 L119 114 L136 99 L128 77 C124 70 119 68 113 70Z"></path>
						<path class="art-limb" d="M108 78 L83 89 L68 75"></path>
						<path class="art-limb" d="M126 81 L149 68 L165 77"></path>
						<path class="art-limb" d="M111 107 L96 130 L77 143"></path>
						<path class="art-limb" d="M121 110 L140 127 L158 137"></path>
						<path class="art-ground" d="M54 151 H170"></path>
					</svg>
					<span>À TON RYTHME</span>
				</div>
			</section>

			<section class="program-section" aria-labelledby="week-title">
				<div class="program-section-heading">
					<div>
						<p class="profile-step">MOUVEMENT</p>
						<h2 id="week-title">Ta semaine, en douceur</h2>
					</div>
					<span class="program-pill">Départ progressif</span>
				</div>
				<div class="session-grid">
					<?php foreach ($program['sessions'] as $index => $session): ?>
						<article class="session-card">
							<span class="session-index"><?= sprintf('%02d', $index + 1) ?></span>
							<p class="session-time"><?= htmlspecialchars($session['time'], ENT_QUOTES, 'UTF-8') ?></p>
							<h3><?= htmlspecialchars($session['name'], ENT_QUOTES, 'UTF-8') ?></h3>
							<p><?= htmlspecialchars($session['detail'], ENT_QUOTES, 'UTF-8') ?></p>
						</article>
					<?php endforeach; ?>
				</div>
				<p class="program-rest-note">Laisse du repos entre les séances. Si tu reprends après une pause, commence par une seule séance et augmente doucement.</p>
			</section>

			<section class="program-section nutrition-section" aria-labelledby="food-title">
				<div class="program-section-heading">
					<div>
						<p class="profile-step">ALIMENTATION</p>
						<h2 id="food-title">Des idées simples, sans régime</h2>
					</div>
					<span class="food-icon" aria-hidden="true">✦</span>
				</div>
				<p class="nutrition-focus"><?= htmlspecialchars($program['food_focus'], ENT_QUOTES, 'UTF-8') ?></p>
				<div class="meal-grid">
					<?php foreach ($program['meals'] as $meal): ?>
						<article class="meal-card">
							<span><?= htmlspecialchars($meal['moment'], ENT_QUOTES, 'UTF-8') ?></span>
							<p><?= htmlspecialchars($meal['idea'], ENT_QUOTES, 'UTF-8') ?></p>
						</article>
					<?php endforeach; ?>
				</div>
				<p class="meal-note">Adapte les exemples à tes goûts, allergies, convictions et à ce que tu as chez toi.</p>
			</section>

			<aside class="wellbeing-note">
				<strong>À garder en tête</strong>
				<p>Ce programme est une suggestion générale, pas un avis médical. La taille et le poids seuls ne permettent pas de définir un besoin alimentaire ou un effort sûr pour chacun. Arrête si tu ressens une douleur inhabituelle ; en cas de problème de santé, blessure ou doute, demande conseil à un professionnel de santé.</p>
			</aside>
		<?php endif; ?>

		<section class="training-cta">
			<div>
				<p class="profile-step">SUIVI QUOTIDIEN</p>
				<h2>Note chaque série</h2>
				<p>Choisis la machine, puis saisis la charge et tes répétitions. Tes séances restent enregistrées dans ton espace.</p>
			</div>
			<div class="training-cta-actions">
				<a href="training.php" class="training-cta-link">Ouvrir mon journal <span aria-hidden="true">→</span></a>
				<a href="community.php" class="training-community-link">Amis & classement</a>
			</div>
		</section>

		<section class="profile-card">
			<p class="profile-step"><?= $profile ? 'TON PROFIL' : 'ÉTAPE 1 · FAISONS CONNAISSANCE' ?></p>
			<h2><?= $profile ? 'Tes informations' : 'Quels sont tes repères ?' ?></h2>
			<p class="profile-intro">Ces informations restent dans ton profil. Elles servent uniquement à mieux adapter ton expérience.</p>

			<form method="post" class="profile-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<div class="profile-grid">
					<div class="profile-field">
						<label for="height_cm">Ta taille</label>
						<div class="profile-input-unit">
							<input id="height_cm" name="height_cm" type="number" min="100" max="250" step="1" value="<?= htmlspecialchars($height, ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex. 175" required>
							<span>cm</span>
						</div>
					</div>
					<div class="profile-field">
						<label for="weight_kg">Ton poids</label>
						<div class="profile-input-unit">
							<input id="weight_kg" name="weight_kg" type="number" min="25" max="300" step="0.1" value="<?= htmlspecialchars($weight, ENT_QUOTES, 'UTF-8') ?>" placeholder="Ex. 70" required>
							<span>kg</span>
						</div>
					</div>
				</div>
				<p class="profile-helper">Tu pourras mettre ces valeurs à jour à tout moment.</p>

				<div class="profile-field">
					<label for="goal">Quel est ton objectif principal ?</label>
					<select id="goal" name="goal" required>
						<option value="" disabled <?= $goal === '' ? 'selected' : '' ?>>Choisis ce qui te correspond</option>
						<?php foreach ($goals as $value => $label): ?>
							<option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $goal === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="profile-field">
					<label for="goal_details">Tu veux nous en dire un peu plus ? <span>(facultatif)</span></label>
					<textarea id="goal_details" name="goal_details" rows="3" maxlength="1000" placeholder="Par exemple : bouger davantage chaque semaine…"><?= $escapedDetails ?></textarea>
				</div>

				<button class="profile-save" type="submit"><?= $profile ? 'Enregistrer les modifications' : 'Enregistrer mon profil' ?></button>
			</form>
		</section>

		<footer class="profile-footer">
			<p>Un objectif à la fois, à ton rythme.</p>
			<div><a href="settings.php">Paramètres</a><a href="logout.php">Se déconnecter</a></div>
		</footer>
	</main>
</body>
</html>
