<?php

declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Atelier — Votre espace</title>
	<link rel="stylesheet" href="./style.css">
	<script src="./motion.js" defer></script>
</head>
<body>
	<main class="card">
		<aside class="intro">
			<div><h1>Tout commence par une idée.</h1><p>Retrouvez votre espace et donnez vie à vos projets, simplement et à votre rythme.</p></div>
			<div class="note">Un espace pensé pour vous.</div>
		</aside>
		<section class="content" aria-label="Accès à votre compte">
			<h2 id="title">Bon retour parmi nous</h2>
			<p class="subtitle" id="subtitle">Connectez-vous pour retrouver votre espace.</p>
			<div class="tabs" role="tablist" aria-label="Choisir une option">
				<button class="tab" id="login-tab" type="button" role="tab" aria-selected="true">Connexion</button>
				<button class="tab" id="signup-tab" type="button" role="tab" aria-selected="false">Inscription</button>
			</div>
			<form id="account-form">
				<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
				<input type="hidden" name="action" id="action" value="login">
				<div class="field" id="name-wrap" hidden><label for="name">Nom complet</label><input id="name" name="name" type="text" autocomplete="name" placeholder="Camille Martin"></div>
				<div class="field" id="username-wrap" hidden><label for="username">Pseudo</label><input id="username" name="username" type="text" autocomplete="nickname" minlength="3" maxlength="20" pattern="[A-Za-z][A-Za-z0-9_]{2,19}" placeholder="Ex. CamilleFit" aria-describedby="username-help"><small id="username-help">3 à 20 caractères : lettres, chiffres et _, en commençant par une lettre. Il doit être unique.</small></div>
				<div class="field"><label for="email">Adresse e-mail</label><input id="email" name="email" type="email" autocomplete="email" placeholder="vous@exemple.fr" required></div>
				<div class="field"><label for="password">Mot de passe</label><input id="password" name="password" type="password" autocomplete="current-password" placeholder="8 caractères minimum" minlength="8" required></div>
				<div class="field" id="confirm-wrap" hidden><label for="confirm">Confirmer le mot de passe</label><input id="confirm" name="confirm" type="password" autocomplete="new-password" placeholder="Saisissez à nouveau le mot de passe" minlength="8"></div>
				<div class="options" id="login-options"><label class="check"><input type="checkbox" name="remember"> Se souvenir de moi</label><a href="#mot-de-passe-oublie">Mot de passe oublié ?</a></div>
				<div class="options" id="signup-options" hidden><label class="check"><input id="terms" name="terms" type="checkbox"> J’accepte les conditions d’utilisation</label></div>
				<button class="submit" id="submit" type="submit">Se connecter</button>
			</form>
			<?php if (isset($_GET['account_blocked']) && $_GET['account_blocked'] === '1'): ?>
				<p class="status-message" data-type="error" role="alert">Ce compte n’est plus actif. Contactez l’administrateur.</p>
			<?php endif; ?>
			<p class="status-message" id="form-status" role="status" aria-live="polite"></p>
			<p class="legal">En continuant, vous acceptez nos <a href="#conditions">conditions d’utilisation</a> et notre <a href="#confidentialite">politique de confidentialité</a>.</p>
		</section>
	</main>
	<script>
		const tabs = [document.querySelector('#login-tab'), document.querySelector('#signup-tab')];
		const form = document.querySelector('#account-form');
		const password = document.querySelector('#password');
		const confirm = document.querySelector('#confirm');
		const status = document.querySelector('#form-status');
		const terms = document.querySelector('#terms');
		let signup = false;

		function setMode(value) {
			signup = value;
			tabs[0].setAttribute('aria-selected', String(!signup));
			tabs[1].setAttribute('aria-selected', String(signup));
			document.querySelector('#name-wrap').hidden = !signup;
			document.querySelector('#username-wrap').hidden = !signup;
			document.querySelector('#confirm-wrap').hidden = !signup;
			document.querySelector('#login-options').hidden = signup;
			document.querySelector('#signup-options').hidden = !signup;
			document.querySelector('#name').required = signup;
			document.querySelector('#username').required = signup;
			confirm.required = signup;
			terms.required = signup;
			document.querySelector('#action').value = signup ? 'register' : 'login';
			password.autocomplete = signup ? 'new-password' : 'current-password';
			document.querySelector('#title').textContent = signup ? 'Créez votre compte' : 'Bon retour parmi nous';
			document.querySelector('#subtitle').textContent = signup ? 'Rejoignez-nous, cela ne prend qu’un instant.' : 'Connectez-vous pour retrouver votre espace.';
			document.querySelector('#submit').textContent = signup ? 'Créer mon compte' : 'Se connecter';
			status.textContent = '';
		}

		tabs[0].addEventListener('click', () => setMode(false));
		tabs[1].addEventListener('click', () => setMode(true));

		form.addEventListener('submit', async event => {
			event.preventDefault();

			if (signup && password.value !== confirm.value) {
				confirm.setCustomValidity('Les mots de passe ne correspondent pas.');
				confirm.reportValidity();
				return;
			}

			confirm.setCustomValidity('');
			status.textContent = 'Veuillez patienter…';
			status.dataset.type = '';

			const response = await fetch('auth.php', {
				method: 'POST',
				headers: { 'Accept': 'application/json' },
				body: new FormData(form),
			});
			const result = await response.json();

			status.textContent = result.message;
			status.dataset.type = result.success ? 'success' : 'error';

			if (result.success && signup) {
				const email = document.querySelector('#email').value;
				setMode(false);
				document.querySelector('#email').value = email;
				password.value = '';
				status.textContent = result.message;
				status.dataset.type = 'success';
			} else if (result.success) {
				window.location.href = 'dashboard.php';
			}
		});

		confirm.addEventListener('input', () => confirm.setCustomValidity(''));
	</script>
</body>
</html>
