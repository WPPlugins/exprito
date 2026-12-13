(() => {
	const links = document.querySelectorAll('#wpadminbar .exprito-toolbar-item > .ab-item');

	for (const link of links) {
		const reset = () => {
			if (!link.matches(':hover, :focus-visible')) {
				link.classList.remove('exprito-tooltip-dismissed');
			}
		};

		link.addEventListener('pointerleave', reset);
		link.addEventListener('blur', reset);
	}

	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') {
			for (const link of links) {
				if (link.matches(':hover, :focus-visible')) {
					link.classList.add('exprito-tooltip-dismissed');
				}
			}
		}
	});
})();
