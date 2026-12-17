(() => {
	const root = document.documentElement;
	const reduceMotion = root.dataset.reducedMotion === 'true'
		|| window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	if (reduceMotion || !('IntersectionObserver' in window)) {
		return;
	}

	const revealTargets = document.querySelectorAll([
		'.card',
		'.intro',
		'.content',
		'.profile-header',
		'.profile-summary',
		'.program-hero',
		'.program-section',
		'.session-card',
		'.meal-card',
		'.training-cta',
		'.workout-card',
		'.workout-history',
		'.exercise-card',
		'.history-entry',
		'.progress-card',
		'.community-card',
		'.leaderboard-list li',
		'.settings-card',
		'.weekly-goal-card',
	].join(','));

	if (!revealTargets.length) {
		return;
	}

	revealTargets.forEach(element => element.setAttribute('data-motion-reveal', ''));
	root.classList.add('motion-ready');

	const observer = new IntersectionObserver((entries, currentObserver) => {
		entries.forEach(entry => {
			if (entry.isIntersecting) {
				entry.target.classList.add('motion-visible');
				currentObserver.unobserve(entry.target);
			}
		});
	}, {
		threshold: 0.08,
		rootMargin: '0px 0px -24px 0px',
	});

	revealTargets.forEach(element => observer.observe(element));
})();
