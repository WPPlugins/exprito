(() => {
	const form = document.querySelector('.exprito-schedule');
	if (!form) {
		return;
	}

	const { __ } = wp.i18n;
	const select = form.querySelector('select');
	const save = form.querySelector('.exprito-save-schedule');
	const check = document.querySelector('.exprito-check-button');
	const nextCheck = document.querySelector('#exprito-next-check');
	const status = document.querySelector('.exprito-schedule-status');
	const paused = document.querySelector('#exprito-alerts-paused');
	let savedInterval = select.value;
	const errorMessage = __('Could not confirm the new interval. Try again or reload to check the saved interval.', 'exprito');

	async function saveInterval() {
		if (select.disabled) {
			return;
		}

		const data = new FormData(form);
		data.append('exprito_async', '1');
		const requested = select.value;
		const restoreFocus = document.activeElement === select || document.activeElement === save;
		select.disabled = true;
		if (save) {
			save.disabled = true;
		}
		check.disabled = true;
		status.classList.remove('exprito-schedule-error');
		status.textContent = __('Saving interval…', 'exprito');

		try {
			const response = await fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' });
			const result = await response.json();
			if (!response.ok || !result.success || typeof result.data?.next_check !== 'string') {
				throw new Error(result.data?.message || errorMessage);
			}

			savedInterval = requested;
			nextCheck.textContent = result.data.next_check;
			nextCheck.hidden = !result.data.next_check;
			if (paused) {
				paused.hidden = requested !== 'off';
			}
			if (save) {
				save.hidden = true;
			}
			status.textContent = __('Interval saved.', 'exprito');
		} catch (error) {
			select.value = savedInterval;
			status.classList.add('exprito-schedule-error');
			status.textContent = error instanceof SyntaxError || error instanceof TypeError ? errorMessage : error.message;
		} finally {
			select.disabled = false;
			if (save) {
				save.disabled = false;
			}
			check.disabled = false;
			if (restoreFocus && document.activeElement === document.body) {
				select.focus();
			}
		}
	}

	select.addEventListener('change', saveInterval);
	form.addEventListener('submit', (event) => {
		event.preventDefault();
		saveInterval();
	});
})();
