(function () {
	const pills = document.querySelectorAll('#pxCategoryPills .px-pill');
	const searchInput = document.getElementById('pxSearchInput');
	const inStockCheckbox = document.getElementById('pxInStockOnly');
	const grid = document.getElementById('pxProductGrid');
	const cards = grid ? Array.from(grid.querySelectorAll('.px-card')) : [];

	let activeCat = 'all';

	function applyFilters() {
		const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
		const onlyStock = inStockCheckbox ? inStockCheckbox.checked : false;
		let visibleCount = 0;

		cards.forEach((card) => {
			const cat = card.dataset.cat || '';
			const stock = parseFloat(card.dataset.stock || '0');
			const hay = card.dataset.search || '';

			const matchCat = activeCat === 'all' || cat === activeCat;
			const matchSearch = !q || hay.includes(q);
			const matchStock = !onlyStock || stock > 0;

			const show = matchCat && matchSearch && matchStock;
			card.style.display = show ? '' : 'none';
			if (show) visibleCount++;
		});

		let empty = document.getElementById('pxEmptyState');
		if (visibleCount === 0 && grid) {
			if (!empty) {
				empty = document.createElement('div');
				empty.id = 'pxEmptyState';
				empty.className = 'px-empty';
				empty.textContent = 'No pieces match your current filter.';
				grid.appendChild(empty);
			}
		} else if (empty) {
			empty.remove();
		}
	}

	pills.forEach((pill) => {
		pill.addEventListener('click', () => {
			pills.forEach((p) => p.classList.remove('is-active'));
			pill.classList.add('is-active');
			activeCat = pill.dataset.cat || 'all';
			applyFilters();
		});
	});

	if (searchInput) searchInput.addEventListener('input', applyFilters);
	if (inStockCheckbox) inStockCheckbox.addEventListener('change', applyFilters);

	// Order Modal
	const modal = document.getElementById('pxOrderModal');
	const closeBtn = document.getElementById('pxModalClose');
	const form = document.getElementById('pxOrderForm');
	const msgBox = document.getElementById('pxOrderMsg');
	const submitBtn = document.getElementById('pxOrderSubmit');

	function openModal(btn) {
		document.getElementById('pxProdId').value = btn.dataset.id || '0';
		document.getElementById('pxProdRef').value = btn.dataset.ref || '';
		document.getElementById('pxProdLabel').value = btn.dataset.label || '';
		document.getElementById('pxProdDisplay').value = `${btn.dataset.label} — ${btn.dataset.price}`;
		msgBox.className = 'px-msg';
		msgBox.textContent = '';
		modal.classList.add('is-open');
	}

	document.querySelectorAll('.px-order-btn').forEach((btn) => {
		btn.addEventListener('click', () => openModal(btn));
	});

	if (closeBtn) {
		closeBtn.addEventListener('click', () => modal.classList.remove('is-open'));
	}
	if (modal) {
		modal.addEventListener('click', (e) => {
			if (e.target === modal) modal.classList.remove('is-open');
		});
	}

	if (form) {
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			submitBtn.disabled = true;
			submitBtn.textContent = 'Sending...';
			msgBox.className = 'px-msg';

			const payload = Object.fromEntries(new FormData(form).entries());

			try {
				const res = await fetch(Pix0raConfig.orderEndpoint, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': Pix0raConfig.nonce,
					},
					body: JSON.stringify(payload),
				});
				const data = await res.json();
				if (res.ok && data.ok) {
					msgBox.className = 'px-msg is-ok';
					msgBox.textContent = data.message || 'Order request sent!';
					form.reset();
				} else {
					msgBox.className = 'px-msg is-err';
					msgBox.textContent = data.message || 'Could not submit order.';
				}
			} catch (err) {
				msgBox.className = 'px-msg is-err';
				msgBox.textContent = 'Network error. Please try again.';
			} finally {
				submitBtn.disabled = false;
				submitBtn.textContent = 'Send Order Request';
			}
		});
	}
})();
