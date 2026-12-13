(() => {
	const picker = document.querySelector('.exprito-recipients');
	if (!picker) {
		return;
	}
	const search = picker.querySelector('input[type="search"]');
	const results = picker.querySelector('.exprito-user-results');
	const selected = picker.querySelector('.exprito-user-selected');
	const status = picker.querySelector('.exprito-user-status');
	const { __ } = wp.i18n;
	let timer;
	let request;

	function addUser(user) {
		const id = String(user.id);
		if (Array.from(selected.querySelectorAll('input')).some((input) => input.value === id)) {
			return;
		}
		const input = document.createElement('input');
		input.type = 'hidden';
		input.name = 'exprito_users[]';
		input.value = id;
		const label = document.createElement('span');
		label.textContent = user.label;
		const remove = document.createElement('button');
		remove.textContent = __('Remove', 'exprito');
		remove.type = 'button';
		remove.className = 'button-link exprito-remove-user';
		const row = document.createElement('li');
		row.append(input, label, remove);
		selected.append(row);
		search.value = '';
		results.replaceChildren();
		search.focus();
	}

	selected.addEventListener('click', (event) => {
		if (event.target.matches('.exprito-remove-user')) {
			event.target.closest('li').remove();
			search.focus();
		}
	});
	search.addEventListener('input', () => {
		clearTimeout(timer);
		request?.abort();
		results.replaceChildren();
		status.textContent = '';
		const query = search.value.trim();
		if (query.length < 2) {
			return;
		}
		timer = setTimeout(async () => {
			request = new AbortController();
			try {
				const response = await fetch(picker.dataset.endpoint, {
					method: 'POST',
					body: new URLSearchParams({
						action: 'exprito_notification_users',
						nonce: picker.dataset.nonce,
						search: query
					}),
					signal: request.signal
				});
				const result = await response.json();
				if (!result.success) {
					throw new Error('User search failed.');
				}
				status.textContent = result.data.length ? __('User results available.', 'exprito') : __('No matching users.', 'exprito');
				for (const user of result.data) {
					const row = document.createElement('li');
					const button = document.createElement('button');
					button.textContent = user.label;
					button.type = 'button';
					button.className = 'button-link';
					button.addEventListener('click', () => addUser(user));
					row.append(button);
					results.append(row);
				}
			} catch (error) {
				if (error.name !== 'AbortError') {
					status.textContent = __('Could not search for users.', 'exprito');
				}
			}
		}, 250);
	});
})();
