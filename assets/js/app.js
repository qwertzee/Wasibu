(() => {
	const activeRouteByPage = {
		'index.php': 'home',
		'daftar-menu.php': 'menu',
		'menu.php': 'menu',
		'product.php': 'menu',
		'wishlist.php': 'menu',
		'cart.php': 'cart',
		'checkout.php': 'cart',
		'payment.php': 'cart',
		'order-success.php': 'cart',
		'pesanan-saya.php': 'orders'
	};
	const currentPage = window.location.pathname.split('/').pop() || 'index.php';

	document.querySelectorAll('.customer-navbar').forEach((navbar) => {
		const navLinks = [...navbar.querySelectorAll('[data-customer-nav]')];
		const scrollShadow = () => navbar.classList.toggle('is-scrolled', window.scrollY > 6);
		const menuToggle = navbar.querySelector('[data-customer-menu-open]');
		const mobileSidebar = navbar.querySelector('.customer-mobile-sidebar');
		const menuCloseButtons = [...navbar.querySelectorAll('[data-customer-menu-close]')];
		const mobileMenuLinks = [...navbar.querySelectorAll('.customer-mobile-nav-link')];
		const mobileNavQuery = window.matchMedia('(max-width: 991.98px)');

		const setMobileMenuOpen = (isOpen, restoreFocus = false) => {
			if (!menuToggle || !mobileSidebar) return;
			navbar.classList.toggle('customer-menu-open', isOpen);
			menuToggle.setAttribute('aria-expanded', String(isOpen));
			mobileSidebar.setAttribute('aria-hidden', String(!isOpen));
			mobileSidebar.inert = !isOpen;
			document.body.classList.toggle('customer-sidebar-open', isOpen);
			if (isOpen) {
				navbar.querySelector('.customer-mobile-menu-close')?.focus();
			} else if (restoreFocus) {
				menuToggle.focus();
			}
		};

		const updateActiveLink = () => {
			const hashRoute = currentPage === 'index.php'
				? { '#tentang': 'about', '#kontak': 'contact' }[window.location.hash]
				: null;
			const currentRoute = hashRoute || activeRouteByPage[currentPage];

			navLinks.forEach((link) => {
				const isActive = link.dataset.customerNav === currentRoute;
				link.classList.toggle('is-active', isActive);
				if (isActive) {
					link.setAttribute('aria-current', 'page');
				} else {
					link.removeAttribute('aria-current');
				}
			});
		};

		updateActiveLink();
		window.addEventListener('hashchange', updateActiveLink);
		scrollShadow();
		window.addEventListener('scroll', scrollShadow, { passive: true });

		menuToggle?.addEventListener('click', () => setMobileMenuOpen(true));
		menuCloseButtons.forEach((button) => {
			button.addEventListener('click', () => setMobileMenuOpen(false, true));
		});
		mobileMenuLinks.forEach((link) => {
			link.addEventListener('click', () => setMobileMenuOpen(false));
		});
		const closeMenuOnDesktop = () => {
			if (!mobileNavQuery.matches) {
				setMobileMenuOpen(false);
			}
		};
		if (mobileNavQuery.addEventListener) {
			mobileNavQuery.addEventListener('change', closeMenuOnDesktop);
		} else {
			mobileNavQuery.addListener(closeMenuOnDesktop);
		}
		document.addEventListener('keydown', (event) => {
			if (event.key === 'Escape' && navbar.classList.contains('customer-menu-open')) {
				setMobileMenuOpen(false, true);
			}
		});
	});

	const toast = document.querySelector('[data-customer-toast]') || (() => {
		const element = document.createElement('div');
		element.className = 'customer-action-toast';
		element.dataset.customerToast = '';
		element.setAttribute('role', 'status');
		element.setAttribute('aria-live', 'polite');
		document.body.append(element);
		return element;
	})();
	let toastTimer;
	const showToast = (message, needsLogin = false) => {
		toast.replaceChildren();
		const text = document.createElement('span');
		text.textContent = message;
		toast.append(text);
		if (needsLogin) {
			const links = document.createElement('span');
			links.className = 'customer-toast-links';
			links.innerHTML = '<a href="login.php">Login</a> · <a href="register.php">Daftar</a>';
			toast.append(links);
		}
		toast.classList.add('is-visible');
		window.clearTimeout(toastTimer);
		toastTimer = window.setTimeout(() => toast.classList.remove('is-visible'), 4000);
	};

	document.addEventListener('click', (event) => {
		const stepButton = event.target.closest('[data-quantity-step]');
		if (stepButton) {
			const form = stepButton.closest('[data-quick-add-form]');
			if (!form) return;
			const card = stepButton.closest('[data-product-id]');
			const stock = Number(card?.dataset.stock || 0);
			const field = form.querySelector('[data-quantity-value]');
			const output = form.querySelector('[data-quantity-output]');
			const next = Math.min(stock, Math.max(1, Number(field.value) + Number(stepButton.dataset.quantityStep)));
			field.value = String(next);
			output.textContent = String(next);
			return;
		}

		const wishlistButton = event.target.closest('[data-wishlist-toggle]');
		if (!wishlistButton || wishlistButton.disabled) return;
		wishlistButton.disabled = true;
		const body = new URLSearchParams({
			csrf_token: wishlistButton.dataset.csrfToken || '',
			product_id: wishlistButton.dataset.productId || '',
		});
		fetch('wishlist-action.php', {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
			body: body.toString(),
		}).then(async (response) => {
			const result = await response.json();
			if (!response.ok || !result.success) {
				showToast(result.message || 'Wishlist tidak dapat diperbarui.', response.status === 401);
				return;
			}
			wishlistButton.classList.toggle('is-wishlisted', result.wishlisted);
			wishlistButton.setAttribute('aria-pressed', String(result.wishlisted));
			wishlistButton.setAttribute('aria-label', `${result.wishlisted ? 'Hapus dari' : 'Simpan ke'} Menu Favorit Saya`);
			wishlistButton.querySelector('i').className = `bi ${result.wishlisted ? 'bi-heart-fill' : 'bi-heart'}`;
			if (!result.wishlisted && window.location.pathname.endsWith('/wishlist.php')) {
				wishlistButton.closest('.col-6, .col-md-4, .col-lg-3')?.remove();
				if (!document.querySelector('.customer-product-card')) window.location.reload();
			}
			showToast(result.message);
		}).catch(() => showToast('Wishlist tidak dapat diperbarui. Periksa koneksi lalu coba lagi.'))
			.finally(() => { wishlistButton.disabled = false; });
	});

	document.addEventListener('change', (event) => {
		const variantSelect = event.target.closest('[data-card-variant]');
		if (!variantSelect) return;
		const form = variantSelect.form || variantSelect.closest('[data-quick-add-form]');
		const card = variantSelect.closest('[data-product-id]');
		const selected = variantSelect.options[variantSelect.selectedIndex];
		form.querySelector('[data-variant-value]').value = variantSelect.value;
		const price = card.querySelector('[data-card-price]');
		if (price && selected?.dataset.price) {
			price.textContent = `Rp${Number(selected.dataset.price).toLocaleString('id-ID')}`;
		}
	});

	document.addEventListener('submit', (event) => {
		const form = event.target.closest('[data-quick-add-form]');
		if (!form) return;
		event.preventDefault();
		if (form.dataset.submitting === 'true') return;
		form.dataset.submitting = 'true';
		const submitButton = form.querySelector('button[type="submit"]');
		const variantField = form.querySelector('[data-variant-value]');
		if (variantField && !variantField.value) {
			showToast('Pilih varian sebelum menambahkan ke keranjang.');
			document.querySelector(`[data-card-variant][form="${form.id}"]`)?.focus();
			form.dataset.submitting = 'false';
			return;
		}
		submitButton.disabled = true;
		fetch(form.action, {
			method: 'POST',
			body: new FormData(form),
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
		}).then(async (response) => {
			const result = await response.json();
			if (!response.ok || !result.success) {
				showToast(result.message || 'Menu gagal ditambahkan ke keranjang.');
				return;
			}
			document.querySelectorAll('[data-cart-count]').forEach((badge) => {
				badge.textContent = String(result.cart_count);
				badge.hidden = result.cart_count < 1;
			});
			const card = form.closest('[data-product-id]');
			card.dataset.stock = String(result.remaining_stock);
			const field = form.querySelector('[data-quantity-value]');
			const output = form.querySelector('[data-quantity-output]');
			field.value = '1';
			output.textContent = '1';
			const plusButton = form.querySelector('[data-quantity-step="1"]');
			plusButton.disabled = result.remaining_stock <= 1;
			if (result.remaining_stock < 1) {
				form.querySelectorAll('button').forEach((button) => { button.disabled = true; });
				const message = document.createElement('span');
				message.className = 'customer-product-stock-note';
				message.textContent = 'Jumlah maksimum di keranjang';
				form.replaceWith(message);
			}
			showToast('Berhasil ditambahkan ke keranjang');
		}).catch(() => showToast('Menu gagal ditambahkan ke keranjang. Periksa koneksi lalu coba lagi.'))
			.finally(() => {
				form.dataset.submitting = 'false';
				submitButton.disabled = false;
			});
	});

	const checkoutAccountToggle = document.querySelector('[data-checkout-account-toggle]');
	if (checkoutAccountToggle) {
		checkoutAccountToggle.addEventListener('change', () => {
			const name = document.querySelector('#buyer_name');
			const phone = document.querySelector('#buyer_phone');
			if (checkoutAccountToggle.checked) {
				name.value = checkoutAccountToggle.dataset.accountName || '';
				phone.value = checkoutAccountToggle.dataset.accountPhone || '';
				checkoutAccountToggle.dataset.filledName = name.value;
				checkoutAccountToggle.dataset.filledPhone = phone.value;
			} else {
				if (name.value === checkoutAccountToggle.dataset.filledName) name.value = '';
				if (phone.value === checkoutAccountToggle.dataset.filledPhone) phone.value = '';
			}
		});
	}
})();