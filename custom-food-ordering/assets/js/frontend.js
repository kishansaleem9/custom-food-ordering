/**
 * CFOS frontend v2: multiple menu instances (grid/slider), category filters,
 * add-on modal, cart drawer with delivery zones + local payment gateways
 * (COD / EasyPaisa / JazzCash / Bank Transfer with TID), and direct-buy mode.
 * Vanilla JS, no dependencies. Cart persists in localStorage per site.
 */
(function () {
	'use strict';

	var menus = document.querySelectorAll('[data-cfos-menu]');
	var trackerRoot = document.querySelector('[data-cfos-tracker]');
	if ((!menus.length && !trackerRoot) || typeof window.cfosData === 'undefined') {
		return;
	}

	var cfg = window.cfosData;

	// wp_localize_script casts top-level values to strings; force every
	// numeric config value back to a real number so arithmetic never
	// concatenates (e.g. 550 + "0" === "5500").
	cfg.flatFee = parseFloat(cfg.flatFee) || 0;
	cfg.minOrder = parseFloat(cfg.minOrder) || 0;
	cfg.zones = (cfg.zones || []).map(function (zone) {
		zone.fee = parseFloat(zone.fee) || 0;
		return zone;
	});

	var STORAGE_KEY = 'cfos_cart_v2';
	var cart = loadCart();
	var directOrder = null; // Single-line "Order Now" checkout; leaves the saved cart untouched.
	var modalItem = null;
	var modalDirect = false;
	var modalQty = 1;

	/* ---------- helpers ---------- */

	function loadCart() {
		try {
			var raw = window.localStorage.getItem(STORAGE_KEY);
			var parsed = raw ? JSON.parse(raw) : [];
			return Array.isArray(parsed) ? parsed : [];
		} catch (e) {
			return [];
		}
	}

	function saveCart() {
		try {
			window.localStorage.setItem(STORAGE_KEY, JSON.stringify(cart));
		} catch (e) { /* storage unavailable — cart lives in memory */ }
	}

	function money(n) {
		return cfg.currency + Number(n).toFixed(2);
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) { node.className = className; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function activeLines() {
		return directOrder ? [directOrder] : cart;
	}

	function lineUnitPrice(line) {
		var price = Number(line.price) || 0;
		line.modifiers.forEach(function (m) { price += Number(m.price) || 0; });
		return price;
	}

	function subtotal() {
		return activeLines().reduce(function (sum, line) {
			return sum + lineUnitPrice(line) * line.qty;
		}, 0);
	}

	/* ---------- shared tracking + customer-profile helpers ---------- */

	var PROFILE_KEY = 'cfos_customer_v1';
	var LAST_ORDER_KEY = 'cfos_last_order';

	function readStore(key) {
		try {
			var raw = window.localStorage.getItem(key);
			return raw ? JSON.parse(raw) : null;
		} catch (e) {
			return null;
		}
	}

	function writeStore(key, value) {
		try {
			if (value === null) {
				window.localStorage.removeItem(key);
			} else {
				window.localStorage.setItem(key, JSON.stringify(value));
			}
		} catch (e) { /* storage unavailable */ }
	}

	// Look up an order's live status (order id + phone proves ownership).
	function trackRequest(orderId, phone, onDone, onFail) {
		var body = new window.FormData();
		body.append('action', 'cfos_track_order');
		body.append('nonce', cfg.nonce);
		body.append('order_id', String(orderId));
		body.append('phone', phone);

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (json && json.success) {
					onDone(json.data);
				} else if (onFail) {
					onFail((json && json.data && json.data.message) || cfg.i18n.networkFail);
				}
			})
			.catch(function () {
				if (onFail) { onFail(cfg.i18n.networkFail); }
			});
	}

	// Customer-facing label for a status; pickup orders never say "On the Way".
	function statusLabel(status, orderType) {
		if (status === 'on_the_way' && orderType === 'pickup') {
			return cfg.statusLabels.ready;
		}
		return cfg.statusLabels[status] || status;
	}

	// Remaining minutes against the order's ETA; null once elapsed.
	function etaRemaining(data) {
		var elapsed = Math.floor((data.now_ts - data.created_ts) / 60);
		var left = (data.eta_minutes || 0) - elapsed;
		return left > 0 ? left : null;
	}

	function etaText(data) {
		if (data.status === 'completed' || data.status === 'cancelled') { return ''; }
		var left = etaRemaining(data);
		return left === null ? cfg.i18n.etaSoon : cfg.i18n.etaAbout.replace('%s', String(left));
	}

	/* ================= menu, cart & checkout (menu pages only) ================= */

	if (menus.length && document.getElementById('cfos-drawer')) {

	/* ---------- per-menu wiring: filters + add buttons ---------- */

	menus.forEach(function (menu) {
		var isDirect = menu.getAttribute('data-direct-buy') === '1';

		menu.querySelectorAll('.cfos-filter').forEach(function (btn) {
			btn.addEventListener('click', function () {
				menu.querySelectorAll('.cfos-filter').forEach(function (b) { b.classList.remove('is-active'); });
				btn.classList.add('is-active');
				var slug = btn.getAttribute('data-cfos-filter');
				menu.querySelectorAll('.cfos-card').forEach(function (card) {
					var cats = (card.getAttribute('data-cfos-categories') || '').split(' ');
					card.hidden = slug !== 'all' && cats.indexOf(slug) === -1;
				});
			});
		});

		menu.querySelectorAll('[data-cfos-add]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var card = btn.closest('.cfos-card');
				var item;
				try {
					item = JSON.parse(card.getAttribute('data-cfos-item'));
				} catch (e) {
					return;
				}
				if (!item.modifiers || !item.modifiers.length) {
					commitSelection(item, [], 1, isDirect, btn);
					return;
				}
				openModal(item, isDirect);
			});
		});
	});

	/* ---------- modifier modal ---------- */

	var modal = document.getElementById('cfos-modal');
	var modalForm = document.getElementById('cfos-modal-form');
	var modalTitle = document.getElementById('cfos-modal-title');
	var modalConfirm = document.getElementById('cfos-modal-confirm');
	var modalQtyEl = document.getElementById('cfos-modal-qty');

	function openModal(item, isDirect) {
		modalItem = item;
		modalDirect = isDirect;
		modalQty = 1;
		modalQtyEl.textContent = '1';
		modalTitle.textContent = item.name;
		modalForm.textContent = '';

		item.modifiers.forEach(function (group, gIndex) {
			var fieldset = el('fieldset', 'cfos-modal__group');
			var legend = el('legend', null, group.label + (group.required ? ' *' : ''));
			fieldset.appendChild(legend);

			group.options.forEach(function (option, oIndex) {
				var label = el('label', 'cfos-modal__option');
				var input = document.createElement('input');
				input.type = group.multiple ? 'checkbox' : 'radio';
				input.name = 'group_' + gIndex;
				input.value = String(oIndex);
				input.addEventListener('change', updateModalPrice);
				label.appendChild(input);
				label.appendChild(el('span', null, option.name));
				if (option.price > 0) {
					label.appendChild(el('em', 'cfos-modal__option-price', '+' + money(option.price)));
				}
				fieldset.appendChild(label);
			});
			modalForm.appendChild(fieldset);
		});

		updateModalPrice();
		modal.hidden = false;
		document.body.classList.add('cfos-no-scroll');
	}

	function closeModal() {
		modal.hidden = true;
		modalItem = null;
		document.body.classList.remove('cfos-no-scroll');
	}

	function selectedModifiers() {
		var selections = [];
		modalForm.querySelectorAll('input:checked').forEach(function (input) {
			var gIndex = parseInt(input.name.replace('group_', ''), 10);
			var oIndex = parseInt(input.value, 10);
			var option = modalItem.modifiers[gIndex].options[oIndex];
			selections.push({ group: gIndex, option: oIndex, name: option.name, price: option.price });
		});
		return selections;
	}

	function updateModalPrice() {
		if (!modalItem) { return; }
		var total = modalItem.price;
		selectedModifiers().forEach(function (m) { total += m.price; });
		var verb = modalDirect ? cfg.i18n.orderNow : cfg.i18n.addToCart;
		modalConfirm.textContent = verb + ' · ' + money(total * modalQty);
	}

	modal.querySelectorAll('[data-cfos-modal-close]').forEach(function (node) {
		node.addEventListener('click', closeModal);
	});

	modal.querySelectorAll('[data-cfos-qty]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			modalQty = Math.min(99, Math.max(1, modalQty + parseInt(btn.getAttribute('data-cfos-qty'), 10)));
			modalQtyEl.textContent = String(modalQty);
			updateModalPrice();
		});
	});

	modalConfirm.addEventListener('click', function () {
		if (!modalItem) { return; }
		var missing = modalItem.modifiers.some(function (group, gIndex) {
			return group.required && !modalForm.querySelector('input[name="group_' + gIndex + '"]:checked');
		});
		if (missing) {
			window.alert(cfg.i18n.required);
			return;
		}
		commitSelection(modalItem, selectedModifiers(), modalQty, modalDirect);
		closeModal();
	});

	/* ---------- cart ---------- */

	function makeLine(item, modifiers, qty) {
		return {
			signature: item.id + '|' + modifiers.map(function (m) { return m.group + ':' + m.option; }).join(','),
			id: item.id,
			name: item.name,
			price: item.price,
			qty: qty,
			modifiers: modifiers
		};
	}

	// Direct-buy checks out this line alone and opens checkout immediately.
	// Normal mode is cart-first: merge the line, confirm visually, and let the
	// customer keep browsing — checkout happens later from the cart button.
	function commitSelection(item, modifiers, qty, isDirect, sourceBtn) {
		if (isDirect) {
			directOrder = makeLine(item, modifiers, qty);
			renderCart();
			openDrawer();
			return;
		}
		directOrder = null;
		var line = makeLine(item, modifiers, qty);
		var existing = cart.find(function (l) { return l.signature === line.signature; });
		if (existing) {
			existing.qty = Math.min(99, existing.qty + qty);
		} else {
			cart.push(line);
		}
		saveCart();
		renderCart();
		addedFeedback(sourceBtn);
	}

	// "Added ✓" on the button (when we have one) plus a pulse on the cart toggle.
	function addedFeedback(btn) {
		if (btn) {
			var original = btn.textContent;
			btn.textContent = cfg.i18n.added;
			btn.disabled = true;
			window.setTimeout(function () {
				btn.textContent = original;
				btn.disabled = false;
			}, 1200);
		}
		var toggle = document.getElementById('cfos-cart-toggle');
		toggle.classList.remove('cfos-cart-toggle--pulse');
		void toggle.offsetWidth; // Restart the animation.
		toggle.classList.add('cfos-cart-toggle--pulse');
	}

	function removeLine(index) {
		if (directOrder) {
			directOrder = null;
			closeDrawer();
			renderCart();
			return;
		}
		cart.splice(index, 1);
		saveCart();
		renderCart();
	}

	function renderCart() {
		var container = document.getElementById('cfos-cart-items');
		var countEl = document.getElementById('cfos-cart-count');
		container.textContent = '';

		var lines = activeLines();
		var count = 0;

		if (!lines.length) {
			container.appendChild(el('p', 'cfos-drawer__empty', cfg.i18n.emptyCart));
		}

		lines.forEach(function (line, index) {
			var unit = lineUnitPrice(line);
			count += line.qty;

			var row = el('div', 'cfos-line');
			var info = el('div', 'cfos-line__info');
			info.appendChild(el('strong', null, line.qty + ' × ' + line.name));
			if (line.modifiers.length) {
				info.appendChild(el('small', null, line.modifiers.map(function (m) { return m.name; }).join(', ')));
			}
			row.appendChild(info);

			var side = el('div', 'cfos-line__side');
			side.appendChild(el('span', null, money(unit * line.qty)));
			var remove = el('button', 'cfos-line__remove', '×');
			remove.type = 'button';
			remove.setAttribute('aria-label', cfg.i18n.remove);
			remove.addEventListener('click', function () { removeLine(index); });
			side.appendChild(remove);
			row.appendChild(side);

			container.appendChild(row);
		});

		countEl.textContent = String(cart.reduce(function (n, l) { return n + l.qty; }, 0));
		updateTotals();
	}

	/* ---------- totals: subtotal + delivery fee ---------- */

	function currentDeliveryFee() {
		if (form.order_type && form.order_type.value !== 'delivery') {
			return 0;
		}
		if (cfg.zones.length) {
			var select = document.getElementById('cfos-zone');
			if (!select || select.value === '') { return null; } // Zone not chosen yet.
			var zone = cfg.zones[parseInt(select.value, 10)];
			return zone ? zone.fee : null;
		}
		return cfg.flatFee || 0;
	}

	function updateTotals() {
		var sub = subtotal();
		var feeRow = document.getElementById('cfos-fee-row');
		var fee = currentDeliveryFee();

		document.getElementById('cfos-cart-subtotal').textContent = money(sub);

		if (form.order_type && form.order_type.value === 'delivery' && fee !== null && (cfg.zones.length || cfg.flatFee > 0)) {
			feeRow.hidden = false;
			document.getElementById('cfos-cart-fee').textContent = fee > 0 ? money(fee) : cfg.i18n.free;
		} else {
			feeRow.hidden = true;
		}

		document.getElementById('cfos-cart-total').textContent = money(sub + (fee || 0));
	}

	/* ---------- drawer ---------- */

	var drawer = document.getElementById('cfos-drawer');

	function openDrawer() {
		document.getElementById('cfos-checkout-form').hidden = false;
		document.getElementById('cfos-order-success').hidden = true;
		drawer.hidden = false;
		document.body.classList.add('cfos-no-scroll');
	}

	function closeDrawer() {
		drawer.hidden = true;
		document.body.classList.remove('cfos-no-scroll');
		if (directOrder) {
			directOrder = null;
			renderCart();
		}
	}

	document.getElementById('cfos-cart-toggle').addEventListener('click', function () {
		directOrder = null;
		renderCart();
		openDrawer();
	});
	drawer.querySelectorAll('[data-cfos-drawer-close]').forEach(function (node) {
		node.addEventListener('click', closeDrawer);
	});

	/* ---------- checkout form behavior ---------- */

	var form = document.getElementById('cfos-checkout-form');
	var notice = document.getElementById('cfos-checkout-notice');
	var submitBtn = document.getElementById('cfos-place-order');
	var deliveryFields = document.getElementById('cfos-delivery-fields');
	var paymentInfo = document.getElementById('cfos-payment-info');
	var tidField = document.getElementById('cfos-tid-field');
	var zoneSelect = document.getElementById('cfos-zone');

	function syncOrderType() {
		var isDelivery = form.order_type && form.order_type.value === 'delivery';
		deliveryFields.hidden = !isDelivery;
		updateTotals();
	}

	// Show the selected gateway's account details, instructions, and TID field.
	function syncPayment() {
		if (!form.payment_method) { return; }
		var method = cfg.payments[form.payment_method.value];
		paymentInfo.textContent = '';

		if (!method) {
			paymentInfo.hidden = true;
			tidField.hidden = true;
			return;
		}

		var hasInfo = (method.details && method.details.length) || method.instructions;
		if (hasInfo) {
			(method.details || []).forEach(function (detail) {
				paymentInfo.appendChild(el('div', 'cfos-payment-info__detail', detail));
			});
			if (method.instructions) {
				paymentInfo.appendChild(el('p', 'cfos-payment-info__note', method.instructions));
			}
		}
		paymentInfo.hidden = !hasInfo;
		tidField.hidden = !method.requiresTid;
	}

	if (form.order_type) {
		form.querySelectorAll('input[name="order_type"]').forEach(function (input) {
			input.addEventListener('change', syncOrderType);
		});
	}
	if (form.payment_method) {
		form.querySelectorAll('input[name="payment_method"]').forEach(function (input) {
			input.addEventListener('change', syncPayment);
		});
	}
	if (zoneSelect) {
		zoneSelect.addEventListener('change', updateTotals);
	}

	function showNotice(message) {
		notice.textContent = message;
		notice.hidden = false;
	}

	/* ---------- submit ---------- */

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		notice.hidden = true;

		var lines = activeLines();
		if (!lines.length) {
			showNotice(cfg.i18n.emptyCart);
			return;
		}

		if (cfg.minOrder > 0 && subtotal() < cfg.minOrder) {
			showNotice(cfg.i18n.belowMin + ' ' + money(cfg.minOrder) + '.');
			return;
		}

		var isDelivery = form.order_type && form.order_type.value === 'delivery';
		if (isDelivery && cfg.zones.length && (!zoneSelect || zoneSelect.value === '')) {
			showNotice(cfg.i18n.zoneMissing);
			return;
		}

		var method = form.payment_method ? cfg.payments[form.payment_method.value] : null;
		if (method && method.requiresTid && form.transaction_id.value.trim().length < 4) {
			showNotice(cfg.i18n.tidMissing);
			return;
		}

		var body = new window.FormData();
		body.append('action', 'cfos_place_order');
		body.append('nonce', cfg.nonce);
		body.append('customer_name', form.customer_name.value);
		body.append('customer_phone', form.customer_phone.value);
		body.append('customer_address', form.customer_address.value);
		body.append('order_type', form.order_type ? form.order_type.value : '');
		body.append('payment_method', form.payment_method ? form.payment_method.value : '');
		body.append('transaction_id', form.transaction_id ? form.transaction_id.value : '');
		body.append('delivery_zone', isDelivery && zoneSelect ? zoneSelect.value : '');
		body.append('items', JSON.stringify(lines.map(function (line) {
			return {
				id: line.id,
				qty: line.qty,
				modifiers: line.modifiers.map(function (m) {
					return { group: m.group, option: m.option };
				})
			};
		})));

		// Optional payment screenshot for manual gateways.
		var screenshotInput = document.getElementById('cfos-screenshot');
		if (method && method.requiresTid && screenshotInput && screenshotInput.files.length) {
			body.append('payment_screenshot', screenshotInput.files[0]);
		}

		submitBtn.disabled = true;
		submitBtn.textContent = cfg.i18n.placing;

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (json && json.success) {
					// Remember the customer for auto-fill next time, and the
					// order so the page can keep tracking it.
					writeStore(PROFILE_KEY, {
						name: form.customer_name.value,
						phone: form.customer_phone.value,
						address: form.customer_address.value,
						zone: zoneSelect ? zoneSelect.value : ''
					});
					writeStore(LAST_ORDER_KEY, {
						id: json.data.order_id,
						phone: form.customer_phone.value,
						placed: Date.now()
					});

					if (directOrder) {
						directOrder = null;
					} else {
						cart = [];
						saveCart();
					}
					renderCart();

					// Online gateway: auto-submit the hosted-checkout form.
					if (json.data.redirect && json.data.redirect.url) {
						redirectToGateway(json.data.redirect);
						return;
					}

					form.hidden = true;
					var success = document.getElementById('cfos-order-success');
					var text = json.data.message + ' (#' + json.data.order_id + ' — ' + money(json.data.total) + ')';
					if (json.data.note) {
						text += ' ' + json.data.note;
					}
					document.getElementById('cfos-order-success-msg').textContent = text;
					if (cfg.trackingPage && !success.querySelector('.cfos-track-link')) {
						var trackLink = document.createElement('a');
						trackLink.className = 'cfos-btn cfos-btn--primary cfos-track-link';
						trackLink.href = cfg.trackingPage;
						trackLink.textContent = cfg.i18n.trackOrder;
						success.appendChild(trackLink);
					}
					success.hidden = false;
					initTrackBanner();
				} else {
					showNotice((json && json.data && json.data.message) || cfg.i18n.networkFail);
				}
			})
			.catch(function () {
				showNotice(cfg.i18n.networkFail);
			})
			.finally(function () {
				submitBtn.disabled = false;
				submitBtn.textContent = cfg.i18n.placeOrder;
			});
	});

	// Build and auto-submit a POST form to the gateway's hosted checkout.
	function redirectToGateway(redirect) {
		var gwForm = document.createElement('form');
		gwForm.method = 'POST';
		gwForm.action = redirect.url;
		gwForm.style.display = 'none';
		Object.keys(redirect.fields || {}).forEach(function (key) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = key;
			input.value = redirect.fields[key];
			gwForm.appendChild(input);
		});
		document.body.appendChild(gwForm);
		gwForm.submit();
	}

	// Returning from an online payment: show the outcome.
	function showPaymentReturn() {
		var params = new window.URLSearchParams(window.location.search);
		var result = params.get('cfos_payment');
		if (!result) { return; }
		var banner = el('div', 'cfos-payment-banner cfos-payment-banner--' + (result === 'success' ? 'ok' : 'fail'),
			result === 'success' ? cfg.i18n.paymentOk : cfg.i18n.paymentFail);
		var firstMenu = document.querySelector('[data-cfos-menu]');
		firstMenu.parentNode.insertBefore(banner, firstMenu);
		window.setTimeout(function () { banner.remove(); }, 12000);
	}

	/* ---------- checkout auto-fill from the saved profile ---------- */

	function prefillCheckout() {
		var profile = readStore(PROFILE_KEY);
		if (!profile) { return; }
		if (profile.name && !form.customer_name.value) { form.customer_name.value = profile.name; }
		if (profile.phone && !form.customer_phone.value) { form.customer_phone.value = profile.phone; }
		if (profile.address && !form.customer_address.value) { form.customer_address.value = profile.address; }
		if (zoneSelect && profile.zone !== '' && zoneSelect.querySelector('option[value="' + profile.zone + '"]')) {
			zoneSelect.value = profile.zone;
		}
		updateTotals();
	}

	/* ---------- live banner for the customer's latest order ---------- */

	var bannerTimer = null;

	function initTrackBanner() {
		var last = readStore(LAST_ORDER_KEY);
		if (!last || !last.id) { return; }
		// Finished orders linger for an hour, then the banner retires.
		if (last.done && Date.now() - last.done > 3600000) {
			writeStore(LAST_ORDER_KEY, null);
			return;
		}

		var banner = document.getElementById('cfos-track-banner');
		if (!banner) {
			banner = el('div', 'cfos-track-banner');
			banner.id = 'cfos-track-banner';
			banner.appendChild(el('span', 'cfos-track-banner__text', cfg.i18n.checking));
			if (cfg.trackingPage) {
				var link = document.createElement('a');
				link.href = cfg.trackingPage;
				link.textContent = cfg.i18n.track;
				banner.appendChild(link);
			}
			var dismiss = el('button', 'cfos-track-banner__close', '×');
			dismiss.type = 'button';
			dismiss.setAttribute('aria-label', cfg.i18n.dismiss);
			dismiss.addEventListener('click', function () {
				writeStore(LAST_ORDER_KEY, null);
				banner.remove();
				if (bannerTimer) { window.clearInterval(bannerTimer); }
			});
			banner.appendChild(dismiss);
			var firstMenu = document.querySelector('[data-cfos-menu]');
			firstMenu.parentNode.insertBefore(banner, firstMenu);
		}

		function refresh() {
			trackRequest(last.id, last.phone, function (data) {
				var text = cfg.i18n.yourOrder + ' #' + data.order_id + ' — ' + statusLabel(data.status, data.order_type);
				var eta = etaText(data);
				if (eta) { text += ' · ' + eta; }
				banner.querySelector('.cfos-track-banner__text').textContent = text;
				if (data.status === 'completed' || data.status === 'cancelled') {
					if (!last.done) {
						last.done = Date.now();
						writeStore(LAST_ORDER_KEY, last);
					}
					if (bannerTimer) { window.clearInterval(bannerTimer); }
				}
			}, function () { /* transient failure; next tick retries */ });
		}

		refresh();
		if (bannerTimer) { window.clearInterval(bannerTimer); }
		bannerTimer = window.setInterval(refresh, 20000);
	}

	syncOrderType();
	syncPayment();
	renderCart();
	prefillCheckout();
	showPaymentReturn();
	initTrackBanner();

	} /* ================= end menu/cart block ================= */

	/* ================= order tracking page ================= */

	if (trackerRoot) {
		var trackerForm = document.getElementById('cfos-tracker-form');
		var trackerNotice = document.getElementById('cfos-tracker-notice');
		var trackerResult = document.getElementById('cfos-tracker-result');
		var trackerTimer = null;
		var currentLookup = null;

		// Convenience: prefill from the visitor's own last order.
		var lastOrder = readStore(LAST_ORDER_KEY);
		if (lastOrder && lastOrder.id) {
			document.getElementById('cfos-track-id').value = lastOrder.id;
			document.getElementById('cfos-track-phone').value = lastOrder.phone || '';
		}

		function stepTime(data, status) {
			var entry = null;
			(data.status_log || []).forEach(function (row) {
				if (row.status === status) { entry = row; }
			});
			if (!entry) { return ''; }
			return new Date(entry.time * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
		}

		function renderTracker(data) {
			trackerResult.hidden = false;
			document.getElementById('cfos-tracker-title').textContent =
				cfg.i18n.yourOrder + ' #' + data.order_id + ' — ' + statusLabel(data.status, data.order_type);
			document.getElementById('cfos-tracker-eta').textContent = etaText(data);

			var steps = data.order_type === 'delivery'
				? ['pending', 'preparing', 'on_the_way', 'completed']
				: ['pending', 'preparing', 'completed'];

			var reachedIndex = steps.indexOf(data.status);
			if (data.status === 'cancelled') { reachedIndex = -1; }

			var timeline = document.getElementById('cfos-timeline');
			timeline.textContent = '';
			steps.forEach(function (step, index) {
				var li = el('li', 'cfos-timeline__step');
				if (reachedIndex > index) { li.classList.add('is-done'); }
				if (reachedIndex === index) { li.classList.add('is-active'); }
				li.appendChild(el('span', 'cfos-timeline__dot'));
				li.appendChild(el('strong', null, statusLabel(step, data.order_type)));
				var when = stepTime(data, step);
				if (when) { li.appendChild(el('small', null, when)); }
				timeline.appendChild(li);
			});
			if (data.status === 'cancelled') {
				var cancelled = el('li', 'cfos-timeline__step is-cancelled');
				cancelled.appendChild(el('span', 'cfos-timeline__dot'));
				cancelled.appendChild(el('strong', null, cfg.statusLabels.cancelled));
				timeline.appendChild(cancelled);
			}

			document.getElementById('cfos-tracker-items').textContent =
				(data.items || []).map(function (line) { return line.qty + ' × ' + line.name; }).join(', ') +
				' — ' + money(data.total);
		}

		function lookup(orderId, phone, silent) {
			trackRequest(orderId, phone, function (data) {
				trackerNotice.hidden = true;
				renderTracker(data);
				currentLookup = { id: orderId, phone: phone };
				if (trackerTimer) { window.clearInterval(trackerTimer); }
				if (data.status !== 'completed' && data.status !== 'cancelled') {
					trackerTimer = window.setInterval(function () {
						lookup(currentLookup.id, currentLookup.phone, true);
					}, 15000);
				}
			}, function (message) {
				if (!silent) {
					trackerNotice.textContent = message;
					trackerNotice.hidden = false;
					trackerResult.hidden = true;
				}
			});
		}

		trackerForm.addEventListener('submit', function (event) {
			event.preventDefault();
			trackerNotice.hidden = true;
			lookup(
				parseInt(document.getElementById('cfos-track-id').value, 10) || 0,
				document.getElementById('cfos-track-phone').value,
				false
			);
		});
	}
})();
