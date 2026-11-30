/* iBird AI Support Agent — wp-admin Inbox. Uses the same REST routes as the iBird app. */
(function () {
	'use strict';
	var C = window.AIA_ADMIN;
	if (!C) return;
	var $ = function (s) { return document.querySelector(s); };
	var S = { filter: 'handoff', q: '', rows: [], open: C.open || 0, conv: null, msgs: [], lastId: 0, avail: null, listTimer: null, chatTimer: null };

	function h(tag, attrs, kids) {
		var n = document.createElement(tag);
		if (attrs) Object.keys(attrs).forEach(function (a) {
			if (a === 'text') n.textContent = attrs[a];
			else if (a === 'on') Object.keys(attrs.on).forEach(function (ev) { n.addEventListener(ev, attrs.on[ev]); });
			else if (attrs[a] !== null && attrs[a] !== undefined && attrs[a] !== false) n.setAttribute(a, attrs[a] === true ? '' : attrs[a]);
		});
		(kids || []).forEach(function (k) { if (k) n.appendChild(typeof k === 'string' ? document.createTextNode(k) : k); });
		return n;
	}
	function api(method, path, body) {
		var opt = { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Accept': 'application/json' } };
		if (body) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
		return fetch(C.rest + path, opt).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) { var e = new Error((j && j.message) || ('Error ' + r.status)); e.status = r.status; throw e; }
				return j;
			});
		});
	}
	function when(iso) {
		if (!iso) return '';
		var d = new Date(iso);
		var o = { hour: '2-digit', minute: '2-digit' };
		if (d.toDateString() !== new Date().toDateString()) { o.day = 'numeric'; o.month = 'short'; }
		try { return d.toLocaleString(undefined, Object.assign({ timeZone: C.tz }, o)); } catch (e) { return d.toLocaleString(undefined, o); }
	}
	function uuid() { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'a' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12); }
	function flash(msg) { window.alert(msg); }

	// ── Availability bar ─────────────────────────────────────────────────────
	var LABEL = { online: 'Chat is ON', stopped: 'Chat stopped', snoozed: 'Chat snoozed', holiday: 'Holiday: chat closed', closed_hours: 'Outside working hours', no_staff: 'Nobody on duty' };

	function loadAvail() { return api('GET', 'app/availability').then(renderAvail).catch(function () {}); }

	function renderAvail(a) {
		S.avail = a;
		var box = $('#aia-avail');
		box.innerHTML = '';
		box.className = 'aia-avail ' + (a.online ? 'is-on' : 'is-off');
		var line = LABEL[a.state] || a.state;
		if (a.state === 'snoozed' && a.until) line += ' until ' + when(a.until);
		if (!a.online && a.next_open_at) line += ' · opens ' + when(a.next_open_at);
		var info = h('div', { 'class': 'aia-av-info' }, [
			h('strong', { text: line }),
			a.changed_by ? h('span', { 'class': 'aia-muted', text: ' · last change by ' + a.changed_by + ' ' + when(a.changed_at) }) : null,
			h('div', { 'class': 'aia-muted', text: 'On duty: ' + (a.on_duty.length ? a.on_duty.map(function (u) { return u.name; }).join(', ') : 'nobody') })
		]);
		var snooze = h('select', { 'aria-label': 'Snooze' }, [
			h('option', { value: '', text: 'Snooze…' }), h('option', { value: '15', text: '15 minutes' }), h('option', { value: '30', text: '30 minutes' }),
			h('option', { value: '60', text: '1 hour' }), h('option', { value: '120', text: '2 hours' }), h('option', { value: 'next', text: 'Until next opening' })
		]);
		snooze.addEventListener('change', function () {
			var v = snooze.value; if (!v) return;
			api('POST', 'app/availability/snooze', v === 'next' ? { until: 'next_open' } : { minutes: parseInt(v, 10) }).then(renderAvail).catch(function (e) { flash(e.message); renderAvail(a); });
		});
		var acts = h('div', { 'class': 'aia-av-acts' }, [
			(a.state === 'stopped' || a.state === 'snoozed')
				? h('button', { 'class': 'button button-primary', type: 'button', text: 'Resume chat', on: { click: function () { api('POST', 'app/availability/resume', {}).then(renderAvail); } } })
				: h('button', { 'class': 'button', type: 'button', text: 'Stop chat', on: { click: function () { api('POST', 'app/availability/stop', {}).then(renderAvail); } } }),
			a.state !== 'stopped' ? snooze : null,
			h('label', { 'class': 'aia-duty' }, [
				h('input', { type: 'checkbox', checked: a.me_on_duty, on: { change: function (e) { api('POST', 'app/duty', { on: e.target.checked, source: 'admin' }).then(renderAvail).catch(function (er) { flash(er.message); loadAvail(); }); } } }),
				' I’m on duty'
			])
		]);
		box.appendChild(info);
		box.appendChild(acts);
	}

	// ── List ─────────────────────────────────────────────────────────────────
	function loadList() {
		var q = S.q ? '&q=' + encodeURIComponent(S.q) : '';
		return api('GET', 'app/conversations?filter=' + S.filter + q).then(function (rows) { S.rows = rows; renderList(); }).catch(function () {});
	}

	function renderList() {
		var box = $('#aia-rows');
		box.innerHTML = '';
		if (!S.rows.length) { box.appendChild(h('p', { 'class': 'aia-empty', text: S.filter === 'handoff' ? 'Nobody is waiting.' : 'No conversations.' })); return; }
		S.rows.forEach(function (r) {
			var tags = [h('span', { 'class': 'aia-tag st-' + r.status, text: r.status === 'handoff' ? (r.assigned_user_id ? 'with ' + r.assigned_name : 'waiting') : r.status })];
			if (r.customer_left) tags.push(h('span', { 'class': 'aia-tag left', text: 'left' }));
			if (r.unread) tags.push(h('span', { 'class': 'aia-unread', text: String(r.unread) }));
			box.appendChild(h('button', { type: 'button', 'class': 'aia-row' + (r.id === S.open ? ' on' : ''), on: { click: function () { openConv(r.id); } } }, [
				h('div', { 'class': 'aia-row-top' }, [h('strong', { text: r.customer }), h('span', { 'class': 'aia-muted', text: r.ref + ' · ' + when(r.last_at) })]),
				h('div', { 'class': 'aia-row-text', text: r.last_text || '—' }),
				h('div', { 'class': 'aia-row-tags' }, tags)
			]));
		});
	}

	// ── Conversation ─────────────────────────────────────────────────────────
	function openConv(id) {
		S.open = id; S.msgs = []; S.lastId = 0; S.conv = null;
		renderList();
		$('#aia-chat').innerHTML = '<p class="aia-empty">Loading…</p>';
		refreshConv(true);
	}

	function refreshConv(first) {
		if (!S.open) return Promise.resolve();
		var id = S.open;
		return Promise.all([api('GET', 'app/conversations/' + id), api('GET', 'app/conversations/' + id + '/messages?after=' + S.lastId)]).then(function (r) {
			if (S.open !== id) return;
			S.conv = r[0];
			var fresh = r[1].filter(function (m) { return m.id > S.lastId; });
			fresh.forEach(function (m) { S.msgs.push(m); S.lastId = m.id; });
			if (first) renderChat(); else { renderChatHead(); if (fresh.length) appendMsgs(fresh); }
		}).catch(function (e) { if (first) $('#aia-chat').innerHTML = '<p class="aia-empty">' + e.message + '</p>'; });
	}

	function renderChat() {
		var box = $('#aia-chat');
		box.innerHTML = '';
		box.appendChild(h('div', { id: 'aia-chat-head', 'class': 'aia-chat-head' }));
		box.appendChild(h('div', { id: 'aia-msgs', 'class': 'aia-msgs' }));
		var ta = h('textarea', { id: 'aia-reply', rows: '3', placeholder: 'Reply to the customer… (Enter to send, Shift+Enter for a new line)' });
		ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(false); } });
		box.appendChild(h('div', { 'class': 'aia-compose' }, [ta, h('button', { 'class': 'button button-primary', type: 'button', text: 'Send', on: { click: function () { send(false); } } })]));
		renderChatHead();
		appendMsgs(S.msgs);
	}

	function renderChatHead() {
		var c = S.conv, head = $('#aia-chat-head');
		if (!c || !head) return;
		head.innerHTML = '';
		var who = c.assigned_user_id ? (c.assigned_user_id === C.me ? 'You are handling this chat' : c.assigned_name + ' is handling this chat') : (c.status === 'handoff' ? 'Waiting for someone to reply' : (c.status === 'closed' ? 'Closed' : 'With the assistant'));
		head.appendChild(h('div', {}, [
			h('strong', { text: c.customer + ' · ' + c.ref }),
			c.customer_mobile ? h('span', { 'class': 'aia-muted', text: ' · ' + c.customer_mobile }) : null,
			c.verified_model ? h('span', { 'class': 'aia-muted', text: ' · ' + c.verified_model }) : null,
			h('div', { 'class': 'aia-muted', text: who + (c.customer_left ? ' · customer left the website' : '') }),
			c.page_url ? h('a', { href: c.page_url, target: '_blank', rel: 'noopener', 'class': 'aia-muted', text: c.page_url }) : null
		]));
		var acts = h('div', { 'class': 'aia-chat-acts' });
		if (c.whatsapp_url) acts.appendChild(h('a', { 'class': 'button', href: c.whatsapp_url, target: '_blank', rel: 'noopener', text: 'Continue on WhatsApp' }));
		if (c.assigned_user_id && (c.assigned_user_id === C.me || C.isAdmin)) acts.appendChild(h('button', { 'class': 'button', type: 'button', text: 'Release', on: { click: function () { act('release'); } } }));
		if (c.status !== 'closed') acts.appendChild(h('button', { 'class': 'button', type: 'button', text: 'Close chat', on: { click: function () { if (confirm('Close this chat?')) act('close'); } } }));
		acts.appendChild(h('button', { 'class': 'button', type: 'button', text: 'Save as case', on: { click: function () {
			api('POST', 'app/conversations/' + c.id + '/save-case', {}).then(function (k) { location.href = 'admin.php?page=aiagent-cases&case=' + k.id; }).catch(function (e) { flash(e.message); });
		} } }));
		head.appendChild(acts);
	}

	function appendMsgs(list) {
		var box = $('#aia-msgs');
		if (!box) return;
		list.forEach(function (m) {
			var who = m.from === 'staff' ? (m.staff_name || 'Staff') : (m.from === 'customer' ? 'Customer' : (m.from === 'ai' ? 'Assistant' : ''));
			box.appendChild(h('div', { 'class': 'aia-m ' + m.from }, [
				who ? h('span', { 'class': 'aia-m-who', text: who + ' · ' + when(m.at) }) : h('span', { 'class': 'aia-m-who', text: when(m.at) }),
				m.photo_url ? h('a', { href: m.photo_url + (m.photo_url.indexOf('?') < 0 ? '?' : '&') + '_wpnonce=' + C.nonce, target: '_blank', rel: 'noopener' }, [h('img', { 'class': 'aia-m-photo', src: m.photo_url + (m.photo_url.indexOf('?') < 0 ? '?' : '&') + '_wpnonce=' + C.nonce, alt: '' })]) : null,
				m.text ? h('div', { 'class': 'aia-m-text', text: m.text }) : null,
				m.summary ? h('div', { 'class': 'aia-muted', text: m.summary }) : null
			]));
		});
		box.scrollTop = box.scrollHeight;
	}

	function send(takeOver) {
		var ta = $('#aia-reply');
		var text = ta.value.trim();
		if (!text) return;
		ta.disabled = true;
		var id = S.open;
		api('POST', 'app/conversations/' + id + '/reply', { text: text, client_uuid: uuid(), take_over: takeOver }).then(function () {
			ta.value = '';
			return refreshConv(false);
		}).then(loadList).catch(function (e) {
			if (e.status === 409 && C.isAdmin && !takeOver && confirm(e.message + '\n\nTake over this chat?')) { ta.disabled = false; send(true); return; }
			flash(e.message);
		}).then(function () { ta.disabled = false; ta.focus(); });
	}

	function act(what) {
		api('POST', 'app/conversations/' + S.open + '/' + what, {}).then(function () { return refreshConv(false); }).then(loadList).catch(function (e) { flash(e.message); });
	}

	// ── Polling (only while the tab is visible) ──────────────────────────────
	function tick() {
		if (document.hidden) return;
		loadList();
		loadAvail();
		if (S.open) refreshConv(false);
	}

	document.querySelectorAll('.aia-tabs button').forEach(function (b) {
		b.addEventListener('click', function () {
			document.querySelectorAll('.aia-tabs button').forEach(function (x) { x.classList.remove('on'); });
			b.classList.add('on');
			S.filter = b.getAttribute('data-f');
			loadList();
		});
	});
	var qt;
	$('#aia-q').addEventListener('input', function (e) { clearTimeout(qt); qt = setTimeout(function () { S.q = e.target.value.trim(); loadList(); }, 300); });
	document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });

	loadAvail();
	if (S.open) { S.filter = 'all'; document.querySelectorAll('.aia-tabs button').forEach(function (x) { x.classList.toggle('on', x.getAttribute('data-f') === 'all'); }); openConv(S.open); }
	loadList();
	setInterval(tick, 4000);
})();
