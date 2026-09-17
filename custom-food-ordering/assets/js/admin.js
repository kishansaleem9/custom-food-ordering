/**
 * CFOS admin: kitchen dashboard polling + alerts, generic repeater rows
 * (add-ons meta box, delivery zones), and shortcode copy buttons.
 */
(function () {
	'use strict';

	var cfg = window.cfosAdmin || { i18n: {}, currency: '' };

	/* =====================================================================
	 * Generic repeaters: [data-cfos-repeater] tables with add/remove buttons.
	 * =================================================================== */

	document.querySelectorAll('[data-cfos-repeater]').forEach(function (table) {
		table.addEventListener('click', function (event) {
			var add = event.target.closest('[data-cfos-repeater-add]');
			if (add) {
				event.preventDefault();
				var row = document.createElement('tbody');
				row.innerHTML = add.getAttribute('data-cfos-repeater-row');
				table.querySelector('tbody').appendChild(row.firstElementChild);
				return;
			}
			var remove = event.target.closest('[data-cfos-repeater-remove]');
			if (remove) {
				event.preventDefault();
				remove.closest('tr').remove();
			}
		});
	});

	/* =====================================================================
	 * Shortcode helper: copy buttons.
	 * =================================================================== */

	document.querySelectorAll('[data-cfos-copy]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var text = btn.getAttribute('data-cfos-copy');
			var done = function () {
				var original = btn.textContent;
				btn.textContent = cfg.i18n.copied || 'Copied!';
				window.setTimeout(function () { btn.textContent = original; }, 1500);
			};
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(done);
			} else {
				var area = document.createElement('textarea');
				area.value = text;
				document.body.appendChild(area);
				area.select();
				document.execCommand('copy'); // Fallback for non-secure contexts.
				area.remove();
				done();
			}
		});
	});

	/* =====================================================================
	 * Kitchen dashboard.
	 * =================================================================== */

	var kitchen = document.getElementById('cfos-kitchen');
	if (!kitchen || !window.cfosAdmin) {
		return;
	}

	var board = document.getElementById('cfos-kitchen-board');
	var lastId = parseInt(kitchen.getAttribute('data-last-id'), 10) || 0;
	var audioCtx = null;
	var audioArmed = false;

	// Browsers block audio until a user gesture; arm on first interaction.
	function armAudio() {
		if (audioArmed) { return; }
		try {
			audioCtx = new (window.AudioContext || window.webkitAudioContext)();
			audioArmed = true;
		} catch (e) { /* audio unavailable */ }
		document.removeEventListener('click', armAudio);
		document.removeEventListener('keydown', armAudio);
	}
	document.addEventListener('click', armAudio);
	document.addEventListener('keydown', armAudio);

	// Two-tone chime generated with the Web Audio API (no bundled media file).
	function playAlert() {
		if (!audioCtx) { return; }
		if (audioCtx.state === 'suspended') { audioCtx.resume(); }
		[880, 1174.66].forEach(function (freq, i) {
			var osc = audioCtx.createOscillator();
			var gain = audioCtx.createGain();
			osc.type = 'sine';
			osc.frequency.value = freq;
			gain.gain.setValueAtTime(0.0001, audioCtx.currentTime + i * 0.18);
			gain.gain.exponentialRampToValueAtTime(0.3, audioCtx.currentTime + i * 0.18 + 0.02);
			gain.gain.exponentialRampToValueAtTime(0.0001, audioCtx.currentTime + i * 0.18 + 0.35);
			osc.connect(gain).connect(audioCtx.destination);
			osc.start(audioCtx.currentTime + i * 0.18);
			osc.stop(audioCtx.currentTime + i * 0.18 + 0.4);
		});
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) { node.className = className; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function money(n) {
		return cfg.currency + Number(n).toFixed(2);
	}

	function buildCard(order) {
		var card = el('div', 'cfos-order-card cfos-order-card--' + order.status);
		card.setAttribute('data-order-id', String(order.id));
		card.setAttribute('data-order-type', order.order_type || '');

		var head = el('div', 'cfos-order-card__head');
		head.appendChild(el('strong', null, '#' + order.id + ' — ' + order.name));
		head.appendChild(el('span', 'cfos-order-card__status', cfg.i18n[order.status] || order.status));
		card.appendChild(head);

		var list = el('ul', 'cfos-order-card__items');
		order.items.forEach(function (line) {
			var li = el('li', null, line.qty + ' × ' + line.name);
			if (line.modifiers && line.modifiers.length) {
				li.appendChild(el('small', null, ' (' + line.modifiers.map(function (m) { return m.option; }).join(', ') + ')'));
			}
			list.appendChild(li);
		});
		card.appendChild(list);

		var meta = el('div', 'cfos-order-card__meta');
		meta.appendChild(el('span', null, cfg.i18n[order.order_type] || order.order_type));
		meta.appendChild(el('span', null, order.phone));
		meta.appendChild(el('strong', null, money(order.total)));
		card.appendChild(meta);

		var pay = el('div', 'cfos-order-card__payment');
		var payStatus = order.payment_status || 'cod';
		pay.appendChild(el('span', 'cfos-pay-badge cfos-pay-badge--' + payStatus,
			cfg.i18n['pay_' + payStatus] || payStatus));

		var payText = order.payment;
		if (order.transaction_id) {
			payText += ' · ' + (cfg.i18n.tid || 'TID') + ': ' + order.transaction_id;
		}
		if (order.zone) {
			payText += ' · ' + (cfg.i18n.zone || 'Zone') + ': ' + order.zone;
		}
		pay.appendChild(document.createTextNode(payText));

		if (order.screenshot) {
			var shot = document.createElement('a');
			shot.className = 'cfos-pay-screenshot';
			shot.href = order.screenshot_full || order.screenshot;
			shot.target = '_blank';
			shot.rel = 'noopener';
			shot.title = cfg.i18n.screenshot || '';
			var img = document.createElement('img');
			img.src = order.screenshot;
			img.alt = cfg.i18n.screenshot || '';
			shot.appendChild(img);
			pay.appendChild(shot);
		}
		card.appendChild(pay);

		if (order.order_type === 'delivery' && order.address) {
			card.appendChild(el('p', 'cfos-order-card__address', order.address));
		}

		// Kitchen ETA control.
		var eta = el('div', 'cfos-order-card__eta');
		eta.setAttribute('data-cfos-eta-wrap', '');
		eta.appendChild(el('span', null, cfg.i18n.eta));
		var minus = el('button', 'button', '−5');
		minus.type = 'button';
		minus.setAttribute('data-cfos-eta', '-5');
		eta.appendChild(minus);
		var etaValue = el('strong', null, String(order.eta_minutes || 0));
		etaValue.setAttribute('data-cfos-eta-value', '');
		eta.appendChild(etaValue);
		eta.appendChild(document.createTextNode('m'));
		var plus = el('button', 'button', '+5');
		plus.type = 'button';
		plus.setAttribute('data-cfos-eta', '5');
		eta.appendChild(plus);
		card.appendChild(eta);

		var actions = el('div', 'cfos-order-card__actions');
		if (order.status === 'pending') {
			actions.appendChild(statusButton('preparing', cfg.i18n.start, 'button button-primary'));
		}
		if (order.status === 'preparing' && order.order_type === 'delivery') {
			actions.appendChild(statusButton('on_the_way', cfg.i18n.onWay, 'button button-primary'));
		}
		actions.appendChild(statusButton('completed', cfg.i18n.complete, 'button'));
		if (payStatus !== 'paid') {
			var payBtn = el('button', 'button', cfg.i18n.markPaid);
			payBtn.type = 'button';
			payBtn.setAttribute('data-cfos-pay', 'paid');
			actions.appendChild(payBtn);
		}
		actions.appendChild(statusButton('cancelled', cfg.i18n.cancel, 'button button-link-delete'));
		card.appendChild(actions);

		return card;
	}

	function statusButton(status, label, className) {
		var btn = el('button', className, label);
		btn.type = 'button';
		btn.setAttribute('data-cfos-status', status);
		return btn;
	}

	function renderOrders(orders, prepend) {
		var empty = board.querySelector('.cfos-kitchen__empty');
		if (empty && orders.length) {
			empty.remove();
		}
		orders.forEach(function (order) {
			var existing = board.querySelector('[data-order-id="' + order.id + '"]');
			var card = buildCard(order);
			if (existing) {
				existing.replaceWith(card);
			} else if (prepend) {
				board.insertBefore(card, board.firstChild);
			} else {
				board.appendChild(card);
			}
		});
	}

	function poll() {
		var body = new window.FormData();
		body.append('action', 'cfos_kitchen_poll');
		body.append('nonce', cfg.nonce);
		if (cfg.kitchenKey) { body.append('kitchen_key', cfg.kitchenKey); }
		body.append('after_id', String(lastId));

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (!json || !json.success) { return; }
				var data = json.data;
				if (data.orders.length) {
					renderOrders(data.orders, true);
				}
				if (data.last_id > lastId) {
					lastId = data.last_id;
				}
				if (data.alert) {
					playAlert();
				}
			})
			.catch(function () { /* transient network failure; next tick retries */ });
	}

	window.setInterval(poll, cfg.pollInterval || 10000);

	// ETA adjustment via event delegation.
	board.addEventListener('click', function (event) {
		var etaBtn = event.target.closest('[data-cfos-eta]');
		if (!etaBtn) { return; }
		var card = etaBtn.closest('.cfos-order-card');
		var valueEl = card.querySelector('[data-cfos-eta-value]');
		var next = (parseInt(valueEl.textContent, 10) || 0) + parseInt(etaBtn.getAttribute('data-cfos-eta'), 10);
		next = Math.min(240, Math.max(5, next));

		etaBtn.disabled = true;

		var body = new window.FormData();
		body.append('action', 'cfos_update_eta');
		body.append('nonce', cfg.nonce);
		if (cfg.kitchenKey) { body.append('kitchen_key', cfg.kitchenKey); }
		body.append('order_id', card.getAttribute('data-order-id'));
		body.append('minutes', String(next));

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (json && json.success) {
					valueEl.textContent = String(json.data.eta_minutes);
				}
			})
			.finally(function () { etaBtn.disabled = false; });
	});

	// Mark Paid via event delegation (covers cards added by polling).
	board.addEventListener('click', function (event) {
		var payBtn = event.target.closest('[data-cfos-pay]');
		if (!payBtn) { return; }
		var card = payBtn.closest('.cfos-order-card');
		payBtn.disabled = true;

		var body = new window.FormData();
		body.append('action', 'cfos_update_payment_status');
		body.append('nonce', cfg.nonce);
		if (cfg.kitchenKey) { body.append('kitchen_key', cfg.kitchenKey); }
		body.append('order_id', card.getAttribute('data-order-id'));
		body.append('payment_status', payBtn.getAttribute('data-cfos-pay'));

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (json && json.success) {
					var badge = card.querySelector('.cfos-pay-badge');
					badge.className = 'cfos-pay-badge cfos-pay-badge--paid';
					badge.textContent = cfg.i18n.pay_paid;
					payBtn.remove();
				} else {
					payBtn.disabled = false;
				}
			})
			.catch(function () { payBtn.disabled = false; });
	});

	// Status updates via event delegation (covers cards added by polling).
	board.addEventListener('click', function (event) {
		var btn = event.target.closest('[data-cfos-status]');
		if (!btn) { return; }
		var card = btn.closest('.cfos-order-card');
		var orderId = card.getAttribute('data-order-id');
		var status = btn.getAttribute('data-cfos-status');

		btn.disabled = true;

		var body = new window.FormData();
		body.append('action', 'cfos_update_order_status');
		body.append('nonce', cfg.nonce);
		if (cfg.kitchenKey) { body.append('kitchen_key', cfg.kitchenKey); }
		body.append('order_id', orderId);
		body.append('status', status);

		window.fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (json) {
				if (json && json.success) {
					if (status === 'completed' || status === 'cancelled') {
						card.remove();
						if (!board.querySelector('.cfos-order-card')) {
							board.appendChild(el('p', 'cfos-kitchen__empty', cfg.i18n.noOrders));
						}
					} else {
						card.className = 'cfos-order-card cfos-order-card--' + status;
						card.querySelector('.cfos-order-card__status').textContent = cfg.i18n[status] || status;
						var startBtn = card.querySelector('[data-cfos-status="preparing"]');
						if (startBtn) { startBtn.remove(); }
						var onWayBtn = card.querySelector('[data-cfos-status="on_the_way"]');
						if (status === 'on_the_way' && onWayBtn) {
							onWayBtn.remove();
						}
						// Delivery orders gain the On the Way step once cooking starts.
						if (status === 'preparing' && card.getAttribute('data-order-type') === 'delivery' && !onWayBtn) {
							var completeBtn = card.querySelector('[data-cfos-status="completed"]');
							completeBtn.parentNode.insertBefore(statusButton('on_the_way', cfg.i18n.onWay, 'button button-primary'), completeBtn);
						}
					}
				}
			})
			.finally(function () {
				btn.disabled = false;
			});
	});
})();
