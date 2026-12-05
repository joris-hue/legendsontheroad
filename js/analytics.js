(() => {
	'use strict';

	const endpoint = 'analytics-collect.php';
	const page = window.location.pathname;
	let referrer = '';
	try {
		referrer = document.referrer ? new URL(document.referrer).origin : '';
	} catch (error) {
		referrer = '';
	}

	function send(type, event) {
		const payload = {
			type,
			page,
			referrer
		};
		if (event) {
			payload.event = event;
		}
		fetch(endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(payload),
			keepalive: true,
			credentials: 'omit',
			cache: 'no-store',
			mode: 'same-origin',
			referrerPolicy: 'origin'
		}).catch(() => {});
	}

	send('pageview');

	document.addEventListener('click', (event) => {
		if (!(event.target instanceof Element)) {
			return;
		}
		const link = event.target.closest('a[href]');
		if (!link) {
			return;
		}
		let destination;
		try {
			destination = new URL(link.href, window.location.href);
		} catch (error) {
			return;
		}
		const label = `${link.textContent || ''} ${link.getAttribute('aria-label') || ''}`;
		const isBlossomSignup = destination.hostname === 'form.jotform.com' ||
			destination.hostname.endsWith('.jotform.com') ||
			link.matches('.home-navigation-cta, .home-mobile-cta, .home-button-gold, .blossom-countdown-button') ||
			/\b(inschrijven|inschrijving|schrijf je in)\b/i.test(label);
		if (isBlossomSignup) {
			send('event', 'signup_click');
		}
	});
})();
