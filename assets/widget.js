/*
 * Site Assistant widget.
 *
 * No dependencies and no build step, so it drops into any WordPress theme.
 * Every feature checks its flag before drawing anything: the server enforces
 * the same flags again on each request, so a tampered flag in the browser
 * gains nothing.
 *
 * Message text is never written with innerHTML. Anything that came from a
 * visitor, a model or the catalogue goes in through textContent.
 */
(function () {
	'use strict';

	var CFG = window.WDA_ASSISTANT;
	if (!CFG || !CFG.root) { return; }

	var mount = document.getElementById('wda-assistant-root');
	if (!mount) { return; }

	var flags = CFG.flags || {};
	var on = function (flag) { return !!flags[flag]; };

	/* ---- state --------------------------------------------------------- */

	var state = {
		open: false,
		busy: false,
		nudged: false,
		history: [],
		startCount: 0,
		sessionId: sessionId(),
		nonce: CFG.nonce,
		refreshed: false,
		el: {}
	};

	function sessionId() {
		try {
			var existing = sessionStorage.getItem('wda_session');
			if (existing) { return existing; }
			var fresh = 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
			sessionStorage.setItem('wda_session', fresh);
			return fresh;
		} catch (e) {
			return 'w' + Date.now().toString(36);
		}
	}

	/* ---- small helpers -------------------------------------------------- */

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) { node.className = className; }
		if (text !== undefined && text !== null) { node.textContent = text; }
		return node;
	}

	function icon(paths, viewBox) {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', viewBox || '0 0 24 24');
		svg.setAttribute('fill', 'none');
		svg.setAttribute('stroke', 'currentColor');
		svg.setAttribute('stroke-width', '2');
		svg.setAttribute('stroke-linecap', 'round');
		svg.setAttribute('stroke-linejoin', 'round');
		svg.setAttribute('aria-hidden', 'true');
		paths.forEach(function (d) {
			var p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
			p.setAttribute('d', d);
			svg.appendChild(p);
		});
		return svg;
	}

	/**
	 * Renders text into a node, turning bare URLs into links without ever
	 * passing the text through innerHTML.
	 */
	function writeText(node, text) {
		var pattern = /(https?:\/\/[^\s<>"')]+)/g;
		var index = 0;
		var match;

		while ((match = pattern.exec(text)) !== null) {
			if (match.index > index) {
				node.appendChild(document.createTextNode(text.slice(index, match.index)));
			}
			var link = el('a', null, match[1]);
			link.href = match[1];
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			node.appendChild(link);
			index = match.index + match[1].length;
		}

		if (index < text.length) {
			node.appendChild(document.createTextNode(text.slice(index)));
		}
	}

	function post(path, body) {
		return fetch(CFG.root + path, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': state.nonce
			},
			credentials: 'same-origin',
			body: JSON.stringify(body || {})
		});
	}

	/**
	 * On a page served from a cache, the nonce printed into the HTML may have
	 * expired long before the visitor reads it. A 403 means exactly that, so
	 * fetch a fresh nonce once and retry rather than showing them an error.
	 */
	function api(path, body) {
		return post(path, body).then(function (res) {
			if (res.status !== 403 || state.refreshed) {
				if (!res.ok && res.status !== 200) { throw new Error('HTTP ' + res.status); }
				return res.json();
			}

			state.refreshed = true;

			return fetch(CFG.root + '/nonce', { credentials: 'same-origin', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (d) {
					if (!d || !d.nonce) { throw new Error('HTTP 403'); }
					state.nonce = d.nonce;
					return post(path, body);
				})
				.then(function (res2) {
					if (!res2.ok && res2.status !== 200) { throw new Error('HTTP ' + res2.status); }
					return res2.json();
				});
		});
	}

	function scrollDown() {
		var log = state.el.log;
		if (log) { log.scrollTop = log.scrollHeight; }
		syncHome();
	}

	/**
	 * The back-to-start control is only useful once there is something to go
	 * back from, so it stays hidden on the opening screen. Every append to
	 * the log passes through scrollDown(), which makes this the one place
	 * that has to notice.
	 */
	function syncHome() {
		if (!state.el.home || !state.el.log) { return; }
		state.el.home.hidden = state.el.log.childElementCount <= state.startCount;
	}

	/**
	 * Back to the opening screen without closing the panel.
	 *
	 * The transcript lives in the DOM for as long as the page is open, so
	 * someone who left mid-conversation found the same thread waiting when
	 * they came back, with no way to the starting options short of
	 * reloading the page.
	 */
	function goHome() {
		if (state.busy) { return; }

		state.history = [];
		state.startCount = 0;
		state.el.log.innerHTML = '';

		if (state.el.input) {
			state.el.input.value = '';
			state.el.input.style.height = 'auto';
		}

		greet();

		if (state.el.input) { state.el.input.focus(); }
	}

	/* ---- rendering ------------------------------------------------------ */

	function addMessage(role, text) {
		var cls = role === 'user' ? 'wda-msg wda-msg-user'
			: role === 'note' ? 'wda-msg wda-msg-note'
				: 'wda-msg wda-msg-bot';

		var node = el('div', cls);
		writeText(node, text);
		state.el.log.appendChild(node);
		scrollDown();
		return node;
	}

	function addTyping() {
		var wrap = el('div', 'wda-msg wda-msg-bot wda-typing');
		wrap.appendChild(el('span'));
		wrap.appendChild(el('span'));
		wrap.appendChild(el('span'));
		wrap.setAttribute('aria-label', 'Typing');
		state.el.log.appendChild(wrap);
		scrollDown();
		return wrap;
	}

	function addFeedback(logId) {
		if (!on('feedback') || !logId) { return; }

		var wrap = el('div', 'wda-feedback');
		[['Helpful', 1], ['Not helpful', -1]].forEach(function (pair) {
			var btn = el('button', null, pair[0]);
			btn.type = 'button';
			btn.addEventListener('click', function () {
				wrap.dataset.done = '1';
				api('/feedback', { log_id: logId, rating: pair[1] }).catch(function () {});
			});
			wrap.appendChild(btn);
		});

		state.el.log.appendChild(wrap);
		scrollDown();
	}

	function addCards(products) {
		if (!on('product_cards') || !products || !products.length) { return; }

		var wrap = el('div', 'wda-cards');

		products.slice(0, 3).forEach(function (p) {
			var card = el('a', 'wda-card');
			card.href = p.url;
			card.target = '_blank';
			card.rel = 'noopener noreferrer';

			if (p.image) {
				var img = el('img', 'wda-card-thumb');
				img.src = p.image;
				img.alt = '';
				img.loading = 'lazy';
				card.appendChild(img);
			} else {
				card.appendChild(el('div', 'wda-card-thumb'));
			}

			var body = el('div', 'wda-card-body');
			body.appendChild(el('div', 'wda-card-name', p.name));
			body.appendChild(el('div', 'wda-card-meta', p.price_html || ''));

			if (!p.in_stock) {
				var stock = el('div', 'wda-card-stock', 'Out of stock');
				body.appendChild(stock);

				if (on('back_in_stock')) {
					var notify = el('button', 'wda-chip', 'Notify me');
					notify.type = 'button';
					notify.style.marginTop = '6px';
					notify.addEventListener('click', function (ev) {
						ev.preventDefault();
						ev.stopPropagation();
						openForm('back_in_stock', { product_id: p.id, product_name: p.name });
					});
					body.appendChild(notify);
				}
			}

			card.appendChild(body);
			wrap.appendChild(card);
		});

		state.el.log.appendChild(wrap);
		scrollDown();
	}

	function addComparison(table) {
		if (!table || !table.attributes || !table.attributes.length) { return; }

		var wrap = el('div', 'wda-compare');
		var grid = el('table', 'wda-compare-table');

		var head = el('tr');
		head.appendChild(el('th', null, ''));
		table.names.forEach(function (name, i) {
			var cell = el('th');
			var link = el('a', null, name);
			link.href = table.urls[i] || '#';
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			cell.appendChild(link);
			head.appendChild(cell);
		});
		grid.appendChild(head);

		table.attributes.forEach(function (attr) {
			var row = el('tr');
			row.appendChild(el('th', null, attr.label));
			attr.values.forEach(function (value) {
				row.appendChild(el('td', null, value));
			});
			grid.appendChild(row);
		});

		wrap.appendChild(grid);
		state.el.log.appendChild(wrap);
		scrollDown();
	}

	function requestComparison(ids) {
		api('/compare', { product_ids: ids })
			.then(function (data) { addComparison(data && data.comparison); })
			.catch(function () {});
	}

	function addChips(options) {
		if (!options || !options.length) { return; }

		var wrap = el('div', 'wda-chips');

		options.forEach(function (opt) {
			var chip = el('button', 'wda-chip', opt.label);
			chip.type = 'button';
			chip.addEventListener('click', function () {
				wrap.remove();
				runAction(opt);
			});
			wrap.appendChild(chip);
		});

		state.el.log.appendChild(wrap);
		scrollDown();
	}

	/* ---- action router --------------------------------------------------- */

	function runAction(opt) {
		switch (opt.action) {
			case 'say':
				send(opt.text || opt.label);
				break;
			case 'finder':
				startFinder();
				break;
			case 'faq':
				showFaq();
				break;
			case 'order':
				openForm('order');
				break;
			case 'handover':
				openForm('handover');
				break;
			case 'quote':
				openForm('quote');
				break;
			case 'booking':
				openForm('booking');
				break;
			case 'compare':
				requestComparison(opt.ids || []);
				break;
			case 'wholesale':
				openForm('wholesale');
				break;
			case 'link':
				window.open(opt.url, '_blank', 'noopener');
				break;
			default:
				send(opt.label);
		}
	}

	/**
	 * The FAQ offered as a list of taps.
	 *
	 * The questions come from the settings, so every one is wording the shop
	 * has already signed off. Tapping sends it as an ordinary message, which
	 * the FAQ answers ahead of anything else.
	 */
	function showFaq() {
		var list = (CFG.faq || []);

		if (!list.length) {
			send('What are your delivery options and payment methods?');
			return;
		}

		addMessage('bot', 'Here are the questions people ask most. Tap one, or type your own.');
		addChips(list.map(function (q) {
			return { label: q, action: 'say', text: q };
		}));
	}

	/* ---- product finder --------------------------------------------------- */

	function startFinder() {
		if (!on('product_finder')) { return send('What do you sell?'); }

		addMessage('user', 'Help me find something');
		var typing = addTyping();

		api('/products', { query: '', mode: 'categories' })
			.then(function (data) {
				typing.remove();
				var cats = (data && data.categories) || [];

				if (!cats.length) {
					addMessage('bot', 'Tell me what you are looking for and I will point you in the right direction.');
					return;
				}

				addMessage('bot', 'Sure. What are you most interested in?');

				addChips(cats.slice(0, 6).map(function (c) {
					return { label: c.name, action: 'say', text: 'Show me what you have under ' + c.name };
				}));
			})
			.catch(function () {
				typing.remove();
				addMessage('bot', 'Tell me what you are looking for and I will point you in the right direction.');
			});
	}

	/* ---- forms ------------------------------------------------------------ */

	var FORMS = {
		order: {
			title: 'Check an order',
			intro: 'I need both details that are on your order confirmation.',
			fields: [
				{ name: 'order_ref', label: 'Order number', type: 'text', required: true },
				{ name: 'email', label: 'Email used on the order', type: 'email', required: true }
			],
			submit: 'Check order',
			handler: submitOrder
		},
		handover: {
			title: 'Pass this to the team',
			intro: 'Leave your details and someone will come back to you.',
			fields: [
				{ name: 'name', label: 'Your name', type: 'text' },
				{ name: 'contact', label: 'Email or phone number', type: 'text', required: true },
				{ name: 'question', label: 'What do you need help with?', type: 'textarea' }
			],
			submit: 'Send',
			kind: 'handover'
		},
		quote: {
			title: 'Request a quote',
			intro: 'A few details and we will come back to you with pricing.',
			fields: [
				{ name: 'name', label: 'Your name', type: 'text' },
				{ name: 'contact', label: 'Email or phone number', type: 'text', required: true },
				{ name: 'job_type', label: 'What kind of work?', type: 'text' },
				{ name: 'location', label: 'Area or suburb', type: 'text' },
				{ name: 'detail', label: 'Anything else we should know?', type: 'textarea' }
			],
			submit: 'Request quote',
			kind: 'quote'
		},
		booking: {
			title: 'Request a callback',
			intro: 'When suits you?',
			fields: [
				{ name: 'name', label: 'Your name', type: 'text' },
				{ name: 'contact', label: 'Phone number', type: 'text', required: true },
				{ name: 'preferred_time', label: 'Preferred day and time', type: 'text' }
			],
			submit: 'Request callback',
			kind: 'booking'
		},
		wholesale: {
			title: 'Wholesale enquiry',
			intro: 'Trade and practitioner orders are handled by the team directly.',
			fields: [
				{ name: 'name', label: 'Your name', type: 'text' },
				{ name: 'business', label: 'Business or practice name', type: 'text' },
				{ name: 'contact', label: 'Email or phone number', type: 'text', required: true },
				{ name: 'detail', label: 'What are you looking for?', type: 'textarea' }
			],
			submit: 'Send enquiry',
			kind: 'wholesale'
		},
		back_in_stock: {
			title: 'Back-in-stock alert',
			intro: 'We will email you the moment it returns.',
			fields: [
				{ name: 'contact', label: 'Email address', type: 'email', required: true }
			],
			submit: 'Notify me',
			kind: 'back_in_stock'
		}
	};

	function openForm(key, extra) {
		var spec = FORMS[key];
		if (!spec) { return; }

		var form = el('form', 'wda-form');
		form.appendChild(el('div', 'wda-form-title', spec.title));

		if (extra && extra.product_name) {
			form.appendChild(el('label', null, extra.product_name));
		} else if (spec.intro) {
			form.appendChild(el('label', null, spec.intro));
		}

		var inputs = {};

		spec.fields.forEach(function (field) {
			var label = el('label', null, field.label);
			var input = field.type === 'textarea' ? el('textarea') : el('input');

			if (field.type !== 'textarea') { input.type = field.type; }
			if (field.type === 'textarea') { input.rows = 2; }

			input.name = field.name;
			input.autocomplete = field.name === 'contact' ? 'on' : 'off';

			var id = 'wda-f-' + key + '-' + field.name;
			input.id = id;
			label.htmlFor = id;

			inputs[field.name] = input;
			form.appendChild(label);
			form.appendChild(input);
		});

		var error = el('div', 'wda-form-error');
		error.hidden = true;
		form.appendChild(error);

		var actions = el('div', 'wda-form-actions');
		var submit = el('button', 'wda-btn', spec.submit);
		submit.type = 'submit';

		var cancel = el('button', 'wda-btn wda-btn-ghost', 'Cancel');
		cancel.type = 'button';
		cancel.addEventListener('click', function () { form.remove(); });

		actions.appendChild(submit);
		actions.appendChild(cancel);
		form.appendChild(actions);

		// WhatsApp alternative, where the client has given a number. The link
		// is fetched rather than built here so the team receives the enquiry
		// and product code already written into the message.
		if (CFG.whatsapp && key === 'handover') {
			var wa = el('a', 'wda-chip', 'Message on WhatsApp instead');
			wa.href = CFG.whatsapp;
			wa.target = '_blank';
			wa.rel = 'noopener noreferrer';
			wa.style.textAlign = 'center';
			form.appendChild(wa);

			api('/handover-link', {
				transcript: state.history.slice(-10),
				page_url: location.href,
				product_id: CFG.productId || 0
			}).then(function (data) {
				if (data && data.url) { wa.href = data.url; }
			}).catch(function () {});
		}

		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			error.hidden = true;

			var values = {};
			var missing = false;

			spec.fields.forEach(function (field) {
				var value = inputs[field.name].value.trim();
				values[field.name] = value;
				if (field.required && !value) { missing = true; }
			});

			if (missing) {
				error.textContent = 'Please fill in the required fields.';
				error.hidden = false;
				return;
			}

			if (extra && extra.product_id) { values.product_id = extra.product_id; }

			submit.disabled = true;
			submit.textContent = 'Sending…';

			var done = function (message) {
				form.remove();
				addMessage('bot', message);
			};

			var failed = function (message) {
				submit.disabled = false;
				submit.textContent = spec.submit;
				error.textContent = message;
				error.hidden = false;
			};

			if (spec.handler) {
				spec.handler(values, done, failed);
			} else {
				api('/capture', {
					kind: spec.kind,
					fields: values,
					page_url: location.href,
					transcript: state.history.slice(-10)
				}).then(function (data) {
					if (data && data.error) { return failed(data.error); }
					done((data && data.message) || 'Thanks, that is with the team.');
				}).catch(function () {
					failed('That did not send. Please try again.');
				});
			}
		});

		state.el.log.appendChild(form);
		scrollDown();

		var first = spec.fields[0] && inputs[spec.fields[0].name];
		if (first) { first.focus(); }
	}

	function submitOrder(values, done, failed) {
		api('/order', { order_ref: values.order_ref, email: values.email })
			.then(function (data) {
				if (!data || data.error) {
					return failed((data && data.error) || 'I could not check that right now.');
				}

				var o = data.order;
				var lines = [
					'Order ' + o.order_number + ': ' + o.status_label + '.',
					o.explanation,
					o.placed_on ? 'Placed on ' + o.placed_on + '.' : '',
					o.total ? 'Total ' + o.total + '.' : ''
				];

				if (o.tracking && o.tracking.number) {
					lines.push('Tracking reference ' + o.tracking.number + '.');
				}

				done(lines.filter(Boolean).join(' '));
			})
			.catch(function () {
				failed('I could not check that right now.');
			});
	}

	/* ---- sending ---------------------------------------------------------- */

	function send(text) {
		text = (text || '').trim();
		if (!text || state.busy) { return; }

		state.busy = true;
		state.el.send.disabled = true;

		addMessage('user', text);
		state.history.push({ role: 'user', content: text });

		var typing = addTyping();

		api('/message', {
			message: text,
			history: state.history.slice(0, -1).slice(-8),
			session_id: state.sessionId,
			page_url: location.href,
			product_id: CFG.productId || 0
		}).then(function (data) {
			typing.remove();

			var reply = (data && data.reply) || 'Sorry, I did not catch that.';
			addMessage('bot', reply);
			state.history.push({ role: 'assistant', content: reply });

			if (data.products) { addCards(data.products); }

			if (data.comparable && data.comparable.length > 1 && on('compare')) {
				addChips([{ label: 'Compare these', action: 'compare', ids: data.comparable }]);
			}

			if (data.wholesale && on('wholesale')) {
				addChips([{ label: 'Wholesale enquiry', action: 'wholesale' }]);
			}

			if (!data.refused) { addFeedback(data.log_id); }

			if (data.handover && on('handover')) {
				addChips([{ label: 'Leave my details', action: 'handover' }]);
			}
		}).catch(function () {
			typing.remove();
			addMessage('bot', 'I am having trouble connecting. You can try again, or leave your details and the team will help.');
			if (on('handover')) {
				addChips([{ label: 'Leave my details', action: 'handover' }]);
			}
		}).then(function () {
			state.busy = false;
			state.el.send.disabled = false;
			state.el.input.focus();
		});
	}

	/* ---- panel ------------------------------------------------------------ */

	function buildPanel() {
		var panel = el('div', 'wda-panel');
		panel.hidden = true;
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', (CFG.name || 'Assistant') + ' chat');

		// Header
		var header = el('div', 'wda-header');

		// A supplied logo replaces the initial; the initial is the fallback
		// so the header never looks unfinished on a client who has not set one.
		var avatar;
		if (CFG.logo) {
			avatar = el('div', 'wda-avatar wda-avatar-logo');
			var mark = el('img');
			mark.src = CFG.logo;
			mark.alt = '';
			avatar.appendChild(mark);
		} else {
			avatar = el('div', 'wda-avatar', (CFG.name || 'A').charAt(0).toUpperCase());
		}

		var headText = el('div', 'wda-header-text');
		headText.appendChild(el('div', 'wda-header-name', CFG.name || 'Assistant'));
		headText.appendChild(el('div', 'wda-header-sub', CFG.business || ''));

		var home = el('button', 'wda-header-btn wda-header-home');
		home.type = 'button';
		home.hidden = true;
		home.title = 'Back to start';
		home.setAttribute('aria-label', 'Back to start');
		home.appendChild(icon([
			'M3 10.5 12 3l9 7.5',
			'M5.5 9.5V20a1 1 0 0 0 1 1H10v-6h4v6h3.5a1 1 0 0 0 1-1V9.5'
		]));
		home.addEventListener('click', goHome);

		var close = el('button', 'wda-header-btn wda-header-close', '×');
		close.type = 'button';
		close.setAttribute('aria-label', 'Close chat');
		close.addEventListener('click', function () { toggle(false); });

		header.appendChild(avatar);
		header.appendChild(headText);
		header.appendChild(home);
		header.appendChild(close);

		state.el.home = home;

		// Log
		var log = el('div', 'wda-log');
		log.setAttribute('role', 'log');
		log.setAttribute('aria-live', 'polite');

		// Composer
		var composer = el('form', 'wda-composer');

		var input = el('textarea', 'wda-input');
		input.rows = 1;
		input.placeholder = 'Type your question…';
		input.setAttribute('aria-label', 'Your message');

		input.addEventListener('input', function () {
			input.style.height = 'auto';
			input.style.height = Math.min(input.scrollHeight, 110) + 'px';
		});

		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter' && !ev.shiftKey) {
				ev.preventDefault();
				composer.requestSubmit ? composer.requestSubmit() : submitComposer();
			}
		});

		var sendBtn = el('button', 'wda-icon-btn');
		sendBtn.type = 'submit';
		sendBtn.setAttribute('aria-label', 'Send');
		sendBtn.appendChild(icon(['M22 2 11 13', 'M22 2 15 22l-4-9-9-4 20-7z']));

		if (on('voice_input') && ('webkitSpeechRecognition' in window || 'SpeechRecognition' in window)) {
			composer.appendChild(buildMic(input));
		}

		composer.appendChild(input);
		composer.appendChild(sendBtn);

		function submitComposer() {
			var value = input.value;
			input.value = '';
			input.style.height = 'auto';
			send(value);
		}

		composer.addEventListener('submit', function (ev) {
			ev.preventDefault();
			submitComposer();
		});

		panel.appendChild(header);
		panel.appendChild(log);
		panel.appendChild(composer);

		var disclaimer = el('div', 'wda-disclaimer', 'Automated assistant. Answers may be incomplete.');
		panel.appendChild(disclaimer);

		state.el.panel = panel;
		state.el.log = log;
		state.el.input = input;
		state.el.send = sendBtn;

		return panel;
	}

	function buildMic(input) {
		var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
		var mic = el('button', 'wda-icon-btn wda-mic');
		mic.type = 'button';
		mic.setAttribute('aria-label', 'Dictate');
		mic.appendChild(icon([
			'M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z',
			'M19 10v2a7 7 0 0 1-14 0v-2',
			'M12 19v4'
		]));

		var recognition = null;

		mic.addEventListener('click', function () {
			if (recognition) {
				recognition.stop();
				return;
			}

			recognition = new Recognition();
			recognition.lang = document.documentElement.lang || 'en-ZA';
			recognition.interimResults = false;
			mic.dataset.listening = '1';

			recognition.onresult = function (ev) {
				var said = ev.results[0][0].transcript;
				input.value = input.value ? input.value + ' ' + said : said;
				input.focus();
			};

			recognition.onend = function () {
				mic.dataset.listening = '';
				recognition = null;
			};

			recognition.onerror = recognition.onend;
			recognition.start();
		});

		return mic;
	}

	function greet() {
		if (state.el.log.childElementCount) { return; }

		addMessage('bot', CFG.greeting || 'Hi! How can I help?');

		if (CFG.mock) {
			// Not "sample answers" any more. Without a model this replies from
			// the shop's own FAQ, catalogue and approved sheet, so the answers
			// are real and the old wording undersold them while also misleading
			// anyone who read it. What a visitor actually needs to know is the
			// limit: it looks things up, it does not reason.
			addMessage('note', 'I answer from this shop\u2019s own pages and product list, so I may not handle every question.');
		}

		if (on('quick_replies') && CFG.quickReplies && CFG.quickReplies.length) {
			addChips(CFG.quickReplies);
		}

		// Whatever the opening screen amounts to is the baseline; anything
		// past it means a conversation has started.
		state.startCount = state.el.log.childElementCount;
		syncHome();
	}

	function toggle(open) {
		state.open = open === undefined ? !state.open : open;

		state.el.panel.hidden = !state.open;
		state.el.launcher.hidden = state.open;

		if (state.open) {
			dismissNudge();
			if (state.cancelWelcome) { state.cancelWelcome(); }
			greet();
			state.el.input.focus();
		}
	}

	/* ---- launcher and nudges ------------------------------------------------ */

	function buildLauncher() {
		var button = el('button', 'wda-launcher');
		button.type = 'button';
		button.style.position = 'relative';
		button.appendChild(icon(['M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z']));
		button.appendChild(el('span', null, CFG.launcher || 'Ask a question'));
		button.addEventListener('click', function () { toggle(true); });

		state.el.launcher = button;
		return button;
	}

	function showNudge(text, options) {
		if (state.nudged || state.open) { return; }
		state.nudged = true;

		var bubble = el('div', 'wda-nudge');

		var close = el('button', 'wda-nudge-close', '×');
		close.type = 'button';
		close.setAttribute('aria-label', 'Dismiss');
		close.addEventListener('click', function (ev) {
			ev.stopPropagation();
			dismissNudge();
		});

		var body = el('div', null, text);
		body.style.cursor = 'pointer';
		body.style.paddingRight = '14px';
		body.addEventListener('click', function () {
			toggle(true);
			if (options && options.then) { runAction(options.then); }
		});

		bubble.appendChild(close);
		bubble.appendChild(body);

		state.el.nudge = bubble;
		mount.appendChild(bubble);

		var dot = el('span', 'wda-launcher-dot');
		state.el.launcher.appendChild(dot);
	}

	function dismissNudge() {
		if (state.el.nudge) {
			state.el.nudge.remove();
			state.el.nudge = null;
		}
		var dot = state.el.launcher.querySelector('.wda-launcher-dot');
		if (dot) { dot.remove(); }
	}

	/**
	 * The arrival: say hello, then take up position in the corner.
	 *
	 * Shown once per visit. Anything the visitor does — clicking it, closing
	 * it, opening the chat — cancels the rest of the sequence, because an
	 * animation that carries on after you have engaged with it is the part
	 * that makes these things irritating.
	 */
	function playWelcome() {
		var cfg = CFG.welcome;
		if (!cfg || !on('welcome_intro') || state.open) { return; }

		try {
			if (sessionStorage.getItem('wda_welcomed')) { return; }
			sessionStorage.setItem('wda_welcomed', '1');
		} catch (e) {
			// Private window or blocked storage: show it, just don't remember.
		}

		// Someone who has asked for less motion gets the launcher, no theatre.
		if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			return;
		}

		var card = el('div', 'wda-welcome');
		card.setAttribute('role', 'status');

		var avatar = el('div', 'wda-welcome-avatar');
		if (CFG.logo) {
			var mark = el('img');
			mark.src = CFG.logo;
			mark.alt = '';
			avatar.appendChild(mark);
		} else {
			avatar.textContent = (CFG.name || 'A').charAt(0).toUpperCase();
		}

		var body = el('div', 'wda-welcome-body');
		body.appendChild(el('div', 'wda-welcome-name', CFG.name || 'Assistant'));
		var text = el('div', 'wda-welcome-text', cfg.text || CFG.greeting || 'Hi there!');
		body.appendChild(text);

		var close = el('button', 'wda-welcome-close', '×');
		close.type = 'button';
		close.setAttribute('aria-label', 'Dismiss');

		card.appendChild(avatar);
		card.appendChild(body);
		card.appendChild(close);

		// Hold the launcher back until the card has travelled into its place.
		if (state.el.launcher) { state.el.launcher.dataset.waiting = '1'; }

		var timers = [];
		var done = false;

		function revealLauncher(animate) {
			var l = state.el.launcher;
			if (!l) { return; }
			delete l.dataset.waiting;
			if (!animate) { return; }
			l.dataset.arriving = '1';
			setTimeout(function () { delete l.dataset.arriving; }, 700);
		}

		function finish(opening) {
			if (done) { return; }
			done = true;
			timers.forEach(clearTimeout);

			if (opening) {
				card.remove();
				revealLauncher(false);
				return;
			}

			card.dataset.leaving = '1';

			// The launcher lands just before the card finishes its travel, so
			// the two read as one object arriving rather than two effects.
			setTimeout(function () { revealLauncher(true); }, 330);
			setTimeout(function () { card.remove(); }, 540);
		}

		close.addEventListener('click', function (ev) {
			ev.stopPropagation();
			finish(false);
		});

		card.addEventListener('click', function () {
			finish(true);
			toggle(true);
		});

		mount.appendChild(card);

		var hold = Math.max(2, cfg.hold || 4) * 1000;

		// Swap the greeting for the parting line in place, so the card does
		// not jump while the visitor is mid-sentence.
		if (cfg.parting) {
			timers.push(setTimeout(function () {
				text.dataset.swapping = '1';
				setTimeout(function () {
					text.textContent = cfg.parting;
					text.dataset.swapping = '';
				}, 300);
			}, hold));

			timers.push(setTimeout(function () { finish(false); }, hold + 2600));
		} else {
			timers.push(setTimeout(function () { finish(false); }, hold));
		}

		state.cancelWelcome = function () { finish(true); };
	}

	function wireTriggers() {
		// The arrival, shortly after the page settles.
		if (on('welcome_intro') && CFG.welcome) {
			setTimeout(playWelcome, 900);
		}

		// Dwell time on the page. Suppressed when the welcome already ran,
		// so a visitor is not approached twice on one page.
		if (on('proactive_greeting') && !on('welcome_intro')) {
			setTimeout(function () {
				showNudge(CFG.greeting || 'Need a hand with anything?');
			}, Math.max(5, CFG.dwell || 25) * 1000);
		}

		// Idling on cart or checkout.
		if (on('cart_nudge') && CFG.isCart) {
			setTimeout(function () {
				showNudge('Anything holding up the order? I can check delivery or answer a question.');
			}, 20000);
		}

		// Pointer leaves the window, desktop only.
		if (on('exit_offer') && CFG.coupon && window.matchMedia('(pointer: fine)').matches) {
			document.addEventListener('mouseout', function handler(ev) {
				if (ev.clientY > 0 || state.nudged || state.open) { return; }
				document.removeEventListener('mouseout', handler);
				showNudge('Before you go — use code ' + CFG.coupon + ' at checkout.');
			});
		}
	}

	/* ---- boot ---------------------------------------------------------------- */

	function init() {
		if (CFG.accent) {
			mount.style.setProperty('--wda-accent', CFG.accent);
		}
		// Falls back to the primary, so a one-colour brand needs no second setting.
		mount.style.setProperty('--wda-accent-2', CFG.accent2 || CFG.accent || '#1f6feb');

		mount.appendChild(buildPanel());
		mount.appendChild(buildLauncher());

		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape' && state.open) { toggle(false); }
		});

		// Let a theme or Elementor button open the assistant:
		// <a href="#" data-wda-open>Chat with us</a>
		document.addEventListener('click', function (ev) {
			var trigger = ev.target.closest('[data-wda-open]');
			if (!trigger) { return; }
			ev.preventDefault();
			toggle(true);
			var action = trigger.getAttribute('data-wda-open');
			if (action) { runAction({ action: action, label: action }); }
		});

		wireTriggers();

		window.WDAAssistant = {
			open: function () { toggle(true); },
			close: function () { toggle(false); },
			ask: function (text) { toggle(true); send(text); }
		};
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
