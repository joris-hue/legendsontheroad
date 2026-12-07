(function () {
	document.addEventListener("click", function (event) {
		const target = event.target;
		if (!(target instanceof Element)) {
			return;
		}

		const link = target.closest("a[href]");
		if (
			!(link instanceof HTMLAnchorElement) ||
			link.hostname !== "form.jotform.com" ||
			!link.pathname.startsWith("/legends_the/")
		) {
			return;
		}

		fetch("/analytics-click.php", {
			method: "POST",
			body: "",
			cache: "no-store",
			credentials: "omit",
			keepalive: true,
			mode: "same-origin",
			referrerPolicy: "no-referrer"
		}).then(function (response) {
			if (!response.ok) {
				console.warn("Inschrijfklik kon niet worden geteld.");
			}
		}).catch(function () {
			console.warn("Inschrijfklik kon niet worden geteld.");
		});
	});
})();
