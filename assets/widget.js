/* iBird AI Support Agent — website chat. Mounted by loader.js inside a shadow root. */
(function () {
	'use strict';

	var cfg, root, launcher, el = {}, S;

	// ── Small helpers ────────────────────────────────────────────────────────
	function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { return null; } }
	function t(k) { var d = cfg.strings[S.lang] || cfg.strings.en; return d[k] !== undefined ? d[k] : (cfg.strings.en[k] || k); }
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
	function uuid() {
		if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
		return 'x' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
	}
	function api(method, path, body) {
		var url = cfg.rest + path;
		var opt = { method: method, headers: { 'Accept': 'application/json' }, credentials: 'omit', cache: 'no-store' };
		if (body) { opt.headers['Content-Type'] = 'application/json'; if (body.hp === undefined) body.hp = ''; body.lang = S.lang; body.product_id = cfg.product ? cfg.product.id : 0; opt.body = JSON.stringify(body); }
		return fetch(url, opt).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) { var e = new Error(j && j.message ? j.message : t('error_network')); e.status = r.status; throw e; }
				return j;
			});
		});
	}
	function fmtTime(iso) {
		if (!iso) return '';
		var d = new Date(iso), now = new Date();
		var o = { hour: 'numeric', minute: '2-digit' };
		if (d.toDateString() !== now.toDateString()) o.weekday = 'short';
		try { return new Intl.DateTimeFormat(S.lang === 'ar' ? 'ar' : 'en', Object.assign({ timeZone: cfg.tz }, o)).format(d); }
		catch (e) { try { return new Intl.DateTimeFormat(S.lang === 'ar' ? 'ar' : 'en', o).format(d); } catch (e2) { return d.toLocaleString(); } }
	}

	// ── Styles (scoped to the shadow root) ───────────────────────────────────
	function css() {
		var c = cfg.color, side = cfg.position === 'left' ? 'left' : 'right';
		return '' +
			'*{box-sizing:border-box}' +
			'.p{position:fixed;bottom:90px;' + side + ':20px;z-index:2147483001;width:380px;max-width:calc(100vw - 24px);height:600px;max-height:calc(100vh - 110px);' +
			'background:#fff;color:#1d1d1f;border-radius:16px;box-shadow:0 12px 40px rgba(0,0,0,.28);display:none;flex-direction:column;overflow:hidden;' +
			'font:14px/1.45 system-ui,-apple-system,"Segoe UI",Tahoma,Arial,sans-serif}' +
			'.p.on{display:flex}' +
			'.hd{background:' + c + ';color:#fff;padding:12px 14px;display:flex;align-items:center;gap:10px}' +
			'.hd .ti{flex:1;min-width:0}.hd b{display:block;font-size:15px}' +
			'.st{font-size:12px;opacity:.95;display:flex;align-items:center;gap:6px}' +
			'.dot{width:8px;height:8px;border-radius:50%;background:#bbb;flex:none}.dot.on{background:#3ddc84}' +
			'.ib{background:rgba(255,255,255,.18);border:0;color:#fff;border-radius:8px;padding:6px 9px;cursor:pointer;font:inherit;font-size:12px}' +
			'.ib:hover{background:rgba(255,255,255,.3)}' +
			'.bd{flex:1;overflow-y:auto;padding:14px;background:#f6f7f8;display:flex;flex-direction:column;gap:8px}' +
			'.m{max-width:85%;padding:9px 12px;border-radius:14px;white-space:pre-wrap;word-wrap:break-word;overflow-wrap:anywhere}' +
			'.m.ai,.m.staff{background:#fff;border:1px solid #e6e8eb;align-self:flex-start}' +
			'.m.staff{border-color:' + c + '55;background:' + c + '10}' +
			'.m.customer{background:' + c + ';color:#fff;align-self:flex-end}' +
			'.m .nm{display:block;font-size:11px;font-weight:600;opacity:.75;margin-bottom:2px}' +
			'.sys{align-self:center;font-size:12px;color:#5f6368;text-align:center;padding:2px 10px;max-width:92%}' +
			'.cards{display:flex;flex-direction:column;gap:8px;align-self:stretch}' +
			'.card{display:flex;gap:10px;background:#fff;border:1px solid #e6e8eb;border-radius:12px;padding:8px}' +
			'.card img{width:64px;height:64px;object-fit:cover;border-radius:8px;flex:none;background:#eee}' +
			'.card .ci{flex:1;min-width:0;display:flex;flex-direction:column;gap:3px}' +
			'.card .cn{font-weight:600;font-size:13px;overflow:hidden;text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}' +
			'.card .cp{font-size:13px}.card .cs{font-size:11px;color:#188038}.card .cs.out{color:#c5221f}' +
			'.card .ca{display:flex;gap:6px;margin-top:2px;flex-wrap:wrap}' +
			'.lnk{display:inline-block;text-decoration:none;border-radius:8px;padding:5px 10px;font-size:12px;font-weight:600;border:1px solid ' + c + ';color:' + c + ';background:#fff;cursor:pointer}' +
			'.lnk.fill{background:' + c + ';color:#fff}' +
			'.pb{border:1px solid #cfd3d8;background:#fff;border-radius:10px;height:40px;width:40px;font-size:18px;cursor:pointer;flex:none}' +
			'.pv{align-self:flex-end;max-width:85%;display:flex;flex-direction:column;gap:6px;background:#fff;border:1px solid #e6e8eb;border-radius:12px;padding:8px}' +
			'.pv img{max-width:100%;max-height:220px;border-radius:8px;object-fit:cover}.pv label{font-size:12px;display:flex;gap:6px;align-items:flex-start}' +
			'.src{font-size:11px;opacity:.75;margin-top:6px}.src a{color:inherit}' +
			'.ph{display:block;width:240px;max-width:100%;height:auto;max-height:240px;border-radius:10px;margin-top:8px;object-fit:cover;background:rgba(0,0,0,.06)}.m.customer .ph{margin:0 0 4px}' +
			'.chips{display:flex;flex-wrap:wrap;gap:6px;align-self:stretch}.chips .sys{width:100%;text-align:start;padding:0}' +
			'.wa{display:flex;width:max-content;max-width:100%;align-items:center;gap:6px;background:#25d366;color:#fff;border:0;text-decoration:none;border-radius:10px;padding:8px 12px;font-weight:600;font-size:13px;margin-top:6px}' +
			'.frm{align-self:stretch;background:#fff;border:1px solid #e6e8eb;border-radius:12px;padding:10px;display:flex;flex-direction:column;gap:8px}' +
			'.frm input{font:inherit;padding:9px 10px;border:1px solid #cfd3d8;border-radius:8px;width:100%;background:#fff;color:#1d1d1f}' +
			'.frm .row{display:flex;gap:8px}.frm .err{color:#c5221f;font-size:12px}' +
			'.hp{position:absolute;left:-9999px;width:1px;height:1px;opacity:0}' +
			'.qb{display:grid;grid-template-columns:1fr 1fr;gap:6px;padding:8px 10px;background:#fff;border-top:1px solid #eceef0}' +
			'.q{flex:none;border:1px solid #d5d9de;background:#fff;border-radius:16px;padding:6px 11px;font:inherit;font-size:13px;cursor:pointer;color:#1d1d1f}' +
			'.qb .q{width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-align:center}' +
			'.q:hover{border-color:' + c + '}' +
			'.ft{display:flex;gap:8px;padding:10px;border-top:1px solid #eceef0;background:#fff;align-items:flex-end}' +
			'.ft textarea{flex:1;resize:none;font:inherit;padding:9px 11px;border:1px solid #cfd3d8;border-radius:10px;max-height:110px;min-height:40px;color:#1d1d1f;background:#fff}' +
			'.ft textarea:focus,.frm input:focus{outline:2px solid ' + c + '55;border-color:' + c + '}' +
			'.snd{border:0;background:' + c + ';color:#fff;border-radius:10px;padding:0 14px;height:40px;font:inherit;font-weight:600;cursor:pointer}' +
			'.snd:disabled{opacity:.5;cursor:default}' +
			'.bn{background:#fff8e1;border-top:1px solid #f3e1a5;padding:10px 12px;font-size:13px;display:flex;flex-direction:column;gap:6px}' +
			'.bn .row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}' +
			'.er{color:#c5221f;font-size:12px;padding:0 12px 6px;background:#fff}' +
			'.ty{align-self:flex-start;color:#5f6368;font-size:12px}' +
			'@media (max-width:520px){.p{bottom:0;' + side + ':0;width:100vw;max-width:100vw;height:100%;max-height:100%;border-radius:0}}';
	}

	// ── Build ────────────────────────────────────────────────────────────────
	function build() {
		root.appendChild(h('style', { text: css() }));
		el.panel = h('div', { 'class': 'p', role: 'dialog', 'aria-modal': 'false' });
		el.title = h('b');
		el.dot = h('span', { 'class': 'dot' });
		el.stText = h('span');
		el.lang = h('button', { 'class': 'ib', type: 'button', on: { click: switchLang } });
		el.close = h('button', { 'class': 'ib', type: 'button', on: { click: function () { toggle(false); } } }, ['✕']);
		el.panel.appendChild(h('div', { 'class': 'hd' }, [
			h('div', { 'class': 'ti' }, [el.title, h('span', { 'class': 'st' }, [el.dot, el.stText])]),
			el.lang, el.close
		]));
		el.body = h('div', { 'class': 'bd', 'aria-live': 'polite' });
		el.banner = h('div', { 'class': 'bn' });
		el.banner.style.display = 'none';
		el.quick = h('div', { 'class': 'qb' });
		el.err = h('div', { 'class': 'er' });
		el.err.style.display = 'none';
		el.input = h('textarea', { rows: '1', on: { keydown: onKey, input: autoGrow } });
		el.send = h('button', { 'class': 'snd', type: 'button', on: { click: sendText } });
		el.file = h('input', { type: 'file', accept: 'image/*', 'class': 'hp', tabindex: '-1', on: { change: onPhotoChosen } });
		el.photo = h('button', { 'class': 'pb', type: 'button', on: { click: function () { el.file.value = ''; el.file.click(); } } }, ['📷']);
		el.panel.appendChild(el.body);
		el.panel.appendChild(el.banner);
		el.panel.appendChild(el.quick);
		el.panel.appendChild(el.err);
		el.panel.appendChild(h('div', { 'class': 'ft' }, [el.photo, el.file, el.input, el.send]));
		root.appendChild(el.panel);
		document.addEventListener('visibilitychange', function () { if (!document.hidden) schedule(0); });
		el.panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') toggle(false); });
	}

	function applyLang() {
		el.panel.setAttribute('dir', S.lang === 'ar' ? 'rtl' : 'ltr');
		el.panel.setAttribute('lang', S.lang);
		el.panel.setAttribute('aria-label', t('title'));
		el.title.textContent = (cfg.brand ? cfg.brand + ' · ' : '') + t('title');
		el.lang.textContent = S.lang === 'ar' ? 'EN' : 'ع';
		el.lang.setAttribute('aria-label', S.lang === 'ar' ? 'English' : 'العربية');
		el.close.setAttribute('aria-label', t('close'));
		el.send.textContent = t('send');
		el.photo.setAttribute('aria-label', t('send_photo'));
		el.photo.setAttribute('title', t('send_photo'));
		el.input.placeholder = S.mode === 'search' ? t('placeholder_search') : t('placeholder');
		renderQuick();
		renderStatus();
		renderAll();
	}

	function switchLang() {
		S.lang = S.lang === 'ar' ? 'en' : 'ar';
		store('aia_lang', S.lang);
		applyLang();
	}

	// ── Rendering ────────────────────────────────────────────────────────────
	function renderStatus() {
		var a = S.avail || {};
		el.dot.className = 'dot' + (a.online ? ' on' : '');
		var txt = a.online ? t('online') : t('offline');
		if (!a.online && a.next_open_at) txt += ' · ' + t('back_at').replace('%s', fmtTime(a.next_open_at));
		el.stText.textContent = txt;
	}

	function renderQuick() {
		el.quick.innerHTML = '';
		if (S.conv && S.conv.status === 'handoff') { el.quick.style.display = 'none'; return; }
		el.quick.style.display = '';
		[['btn_search', startSearch], ['btn_warranty', function () { showForm('warranty', true); }],
			['btn_order', function () { showForm('order', true); }], ['btn_person', startPerson]].forEach(function (b) {
			el.quick.appendChild(h('button', { 'class': 'q', type: 'button', text: t(b[0]), on: { click: b[1] } }));
		});
	}

	function renderAll() {
		el.body.innerHTML = '';
		el.body.appendChild(h('div', { 'class': 'm ai', text: t('greeting') + (cfg.product ? '\n' + t('viewing').replace('%s', cfg.product.name) : '') }));
		S.messages.forEach(function (m) { el.body.appendChild(renderMsg(m)); });
		S.local.forEach(function (n) { el.body.appendChild(n); });
		scrollEnd();
	}

	function renderMsg(m) {
		var frag = document.createDocumentFragment();
		if (m.from === 'system') { frag.appendChild(h('div', { 'class': 'sys', text: m.text })); return frag; }
		var who = m.from === 'staff' ? (m.name || t('team')) : '';
		var b = h('div', { 'class': 'm ' + m.from }, [who ? h('span', { 'class': 'nm', text: who }) : null, m.text || '']);
		frag.appendChild(b);
		var p = m.payload;
		if (!p) return frag;
		if (p.type === 'products') frag.appendChild(renderCards(p));
		else if (p.type === 'shop' && p.shop_url) b.appendChild(h('div', {}, [h('a', { 'class': 'lnk', href: p.shop_url, target: '_top', text: t('browse_all') })]));
		else if (p.type === 'whatsapp') b.appendChild(waButton(p.url));
		else if (p.type === 'form' && m.id === lastAiId()) frag.appendChild(formNode(p.form));
		else if (p.type === 'photo' && p.url) {
			b.insertBefore(h('img', { 'class': 'ph', src: p.url, alt: '', loading: 'lazy' }), b.firstChild);
		}
		else if (p.type === 'case' && p.ask_solved && m.id === lastAiId()) {
			frag.appendChild(h('div', { 'class': 'chips' }, [
				h('span', { 'class': 'sys', text: t('case_solved_q') }),
				h('button', { 'class': 'q', type: 'button', text: '✅ ' + t('yes_solved'), on: { click: function (e) { caseFeedback(p.case_id, true, e.target); } } }),
				h('button', { 'class': 'q', type: 'button', text: '✖ ' + t('no_still'), on: { click: function (e) { caseFeedback(p.case_id, false, e.target); } } })
			]));
		}
		else if (p.type === 'ai') {
			if (p.photo) b.appendChild(h('a', { href: p.photo, target: '_blank', rel: 'noopener' }, [h('img', { 'class': 'ph', src: p.photo, alt: '', loading: 'lazy' })]));
			if (p.sources && p.sources.length) {
				var src = h('div', { 'class': 'src' }, [t('sources') + ': ']);
				p.sources.forEach(function (s, i) { if (i) src.appendChild(document.createTextNode(' · ')); src.appendChild(h('a', { href: s.url, target: '_top', text: s.title })); });
				b.appendChild(src);
			}
			if (p.items) frag.appendChild(renderCards({ items: p.items }));
		}
		else if (p.type === 'answer') {
			if (p.photo) b.appendChild(h('a', { href: p.photo, target: '_blank', rel: 'noopener' }, [h('img', { 'class': 'ph', src: p.photo, alt: '', loading: 'lazy' })]));
			if (p.link) b.appendChild(h('div', {}, [h('a', { 'class': 'lnk', href: p.link, target: '_top', text: t('open_link') })]));
			if (p.items) frag.appendChild(renderCards({ items: p.items }));
		}
		if (p.suggest && p.suggest.length && m.id === lastAiId()) frag.appendChild(renderChips(p.suggest, p.type !== 'suggest'));
		return frag;
	}

	/** "Did you mean" chips; tapping one shows that saved answer. */
	function renderChips(list, withLabel) {
		var box = h('div', { 'class': 'chips' }, [withLabel ? h('span', { 'class': 'sys', text: t('did_you_mean') }) : null]);
		list.forEach(function (s) {
			box.appendChild(h('button', { 'class': 'q', type: 'button', text: s.q, on: { click: function (e) {
				e.target.disabled = true;
				ensureConv().then(function () {
					return api('POST', 'widget/conversations/' + S.key + '/answer', { answer_id: s.id, client_uuid: uuid(), after: S.lastId });
				}).then(apply).catch(function (er) { e.target.disabled = false; showError(er.message); });
			} } }));
		});
		return box;
	}

	function lastAiId() {
		for (var i = S.messages.length - 1; i >= 0; i--) if (S.messages[i].from !== 'customer') return S.messages[i].id;
		return 0;
	}

	function renderCards(p) {
		var box = h('div', { 'class': 'cards' });
		(p.items || []).forEach(function (it) {
			var acts = h('div', { 'class': 'ca' }, [h('a', { 'class': 'lnk', href: it.url, target: '_top', text: t('view') })]);
			if (it.cart_url) acts.appendChild(h('a', { 'class': 'lnk fill', href: it.cart_url, target: '_top', text: t('add_to_cart') }));
			else if (it.variable) acts.appendChild(h('a', { 'class': 'lnk fill', href: it.url, target: '_top', text: t('choose_options') }));
			box.appendChild(h('div', { 'class': 'card' }, [
				it.image ? h('img', { src: it.image, alt: '', loading: 'lazy' }) : null,
				h('div', { 'class': 'ci' }, [
					h('span', { 'class': 'cn', text: it.name }),
					it.price ? h('span', { 'class': 'cp', text: it.price }) : null,
					h('span', { 'class': 'cs' + (it.in_stock ? '' : ' out'), text: it.in_stock ? t('in_stock') : t('out_of_stock') }),
					acts
				])
			]));
		});
		if (p.shop_url) box.appendChild(h('a', { 'class': 'lnk', href: p.shop_url, target: '_top', text: t('browse_all') }));
		return box;
	}

	function waButton(url) {
		url = url || (S.avail && S.avail.whatsapp_url);
		if (!url) return null;
		return h('a', { 'class': 'wa', href: url, target: '_blank', rel: 'noopener' }, ['💬 ' + t('whatsapp')]);
	}

	function scrollEnd() { el.body.scrollTop = el.body.scrollHeight; }

	function showError(msg) {
		el.err.textContent = msg || '';
		el.err.style.display = msg ? '' : 'none';
	}

	/** Busy banner: the chat is waiting for the team longer than the wait limit. */
	function renderBanner() {
		var c = S.conv, a = S.avail || {};
		var waiting = c && c.status === 'handoff' && !c.with_staff && c.handoff_at;
		var late = waiting && (Date.now() - new Date(c.handoff_at).getTime()) > (a.wait_minutes || 3) * 60000;
		if (!late || S.bannerDismissed === c.handoff_at || !a.whatsapp_url) { el.banner.style.display = 'none'; return; }
		el.banner.innerHTML = '';
		el.banner.appendChild(h('div', { text: t('busy') }));
		el.banner.appendChild(h('div', { 'class': 'row' }, [
			waButton(a.whatsapp_url),
			h('button', { 'class': 'lnk', type: 'button', text: t('keep_waiting'), on: { click: function () { S.bannerDismissed = c.handoff_at; renderBanner(); } } })
		]));
		el.banner.style.display = '';
	}

	// ── Forms (warranty, order, hand-off) ────────────────────────────────────
	function formNode(kind) {
		var hp = h('input', { 'class': 'hp', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
		var a, b, err = h('div', { 'class': 'err' });
		if (kind === 'handoff') {
			a = h('input', { type: 'text', autocomplete: 'name', placeholder: t('name'), value: (S.conv && S.conv.customer_name) || store('aia_name') || '' });
		} else {
			a = h('input', { type: 'text', inputmode: kind === 'order' ? 'numeric' : 'text', placeholder: kind === 'order' ? t('order_number') : t('serial_or_number') });
		}
		b = h('input', { type: 'tel', autocomplete: 'tel', inputmode: 'tel', placeholder: t('mobile'), value: (S.conv && S.conv.customer_mobile) || store('aia_mobile') || '' });
		var go = h('button', { 'class': 'lnk fill', type: 'button', text: kind === 'handoff' ? t('submit') : t('check') });
		var cancel = h('button', { 'class': 'lnk', type: 'button', text: t('cancel') });
		var node = h('div', { 'class': 'frm' }, [a, b, hp, err, h('div', { 'class': 'row' }, [go, cancel])]);
		cancel.addEventListener('click', function () { node.remove(); S.local = S.local.filter(function (n) { return n !== node; }); });
		go.addEventListener('click', function () {
			var v1 = a.value.trim(), v2 = b.value.trim();
			if (!v1 || !v2) { err.textContent = t('required'); return; }
			go.disabled = true;
			var body = { after: S.lastId, client_uuid: uuid(), hp: hp.value };
			var path;
			if (kind === 'handoff') { body.name = v1; body.mobile = v2; path = '/handoff'; store('aia_name', v1); }
			else { body.kind = kind; body.number = v1; body.mobile = v2; path = '/lookup'; }
			store('aia_mobile', v2);
			ensureConv().then(function () {
				return api('POST', 'widget/conversations/' + S.key + path, body);
			}).then(function (res) {
				node.remove();
				S.local = S.local.filter(function (n) { return n !== node; });
				apply(res);
			}).catch(function (e) { go.disabled = false; err.textContent = e.message; });
		});
		setTimeout(function () { a.focus(); }, 30);
		return node;
	}

	/** Shows a prompt + form locally (no server call until the customer submits). */
	function showForm(kind, withPrompt) {
		if (kind === 'handoff' && S.avail && !S.avail.online) { offerWhatsAppLocally(); return; }
		var prompt = { warranty: 'ask_warranty', order: 'ask_order', handoff: 'handoff_ask' }[kind];
		if (withPrompt) S.local.push(h('div', { 'class': 'm ai', text: t(prompt) }));
		S.local.push(formNode(kind));
		renderAll();
	}

	function startSearch() {
		S.mode = 'search';
		S.local.push(h('div', { 'class': 'm ai', text: t('ask_search') }));
		el.input.placeholder = t('placeholder_search');
		renderAll();
		el.input.focus();
	}

	function startPerson() {
		refreshStatus().then(function () { showForm('handoff', true); });
	}

	/** Offline: ask the server so the offer (and the reference) is in the transcript. */
	function offerWhatsAppLocally() {
		ensureConv().then(function () {
			return api('POST', 'widget/conversations/' + S.key + '/handoff', { after: S.lastId, name: '', mobile: '' });
		}).then(apply).catch(function (e) { showError(e.message); });
	}

	// ── Photos ───────────────────────────────────────────────────────────────
	/** Resize in the browser (longest side 1280 px, JPEG): smaller uploads, and drops EXIF/GPS. */
	function shrink(file) {
		return new Promise(function (resolve, reject) {
			var img = new Image(), url = URL.createObjectURL(file);
			img.onload = function () {
				var max = 1280, w = img.naturalWidth, hh = img.naturalHeight, k = Math.min(1, max / Math.max(w, hh));
				var c = document.createElement('canvas'); c.width = Math.round(w * k); c.height = Math.round(hh * k);
				c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
				URL.revokeObjectURL(url);
				c.toBlob(function (b) { b ? resolve(b) : reject(new Error(t('photo_too_big'))); }, 'image/jpeg', 0.82);
			};
			img.onerror = function () { URL.revokeObjectURL(url); reject(new Error(t('photo_too_big'))); };
			img.src = url;
		});
	}

	function onPhotoChosen() {
		var f = el.file.files && el.file.files[0];
		if (!f) return;
		showError('');
		shrink(f).then(function (blob) {
			var prev = URL.createObjectURL(blob);
			var consent = h('input', { type: 'checkbox' });
			var go = h('button', { 'class': 'lnk fill', type: 'button', text: t('send') });
			var cancel = h('button', { 'class': 'lnk', type: 'button', text: t('cancel') });
			var node = h('div', { 'class': 'pv' }, [h('img', { src: prev, alt: '' }), h('label', {}, [consent, t('photo_consent')]), h('div', { 'class': 'row', style: 'display:flex;gap:8px' }, [go, cancel])]);
			var drop = function () { node.remove(); S.local = S.local.filter(function (n) { return n !== node; }); };
			cancel.addEventListener('click', drop);
			go.addEventListener('click', function () {
				go.disabled = true;
				var fd = new FormData();
				fd.append('photo', blob, 'photo.jpg');
				fd.append('consent', consent.checked ? '1' : '0');
				fd.append('text', el.input.value.trim());
				fd.append('lang', S.lang); fd.append('product_id', cfg.product ? String(cfg.product.id) : '0'); fd.append('after', String(S.lastId)); fd.append('client_uuid', uuid()); fd.append('hp', '');
				el.input.value = '';
				ensureConv().then(function () {
					return fetch(cfg.rest + 'widget/conversations/' + S.key + '/photo', { method: 'POST', body: fd, credentials: 'omit' }).then(function (r) {
						return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error((j && j.message) || t('error_network')); return j; });
					});
				}).then(function (res) { drop(); apply(res); }).catch(function (e) { go.disabled = false; showError(e.message); });
			});
			if (S.mode !== 'text') { S.mode = 'text'; el.input.placeholder = t('placeholder'); }
			S.local.push(h('div', { 'class': 'm ai', text: t('photo_prompt') }));
			S.local.push(node);
			renderAll();
		}).catch(function (e) { showError(e.message); });
	}

	function caseFeedback(caseId, solved, btn) {
		btn.disabled = true;
		api('POST', 'widget/conversations/' + S.key + '/case-feedback', { case_id: caseId, solved: solved, client_uuid: uuid(), after: S.lastId })
			.then(apply).catch(function (e) { btn.disabled = false; showError(e.message); });
	}

	// ── Sending ──────────────────────────────────────────────────────────────
	function onKey(e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); sendText(); } }
	function autoGrow() { el.input.style.height = 'auto'; el.input.style.height = Math.min(el.input.scrollHeight, 110) + 'px'; }

	function sendText() {
		var text = el.input.value.trim();
		if (!text || S.sending) return;
		S.sending = true;
		el.send.disabled = true;
		showError('');
		var intent = S.mode;
		S.mode = 'text';
		el.input.placeholder = t('placeholder');
		var pending = h('div', { 'class': 'm customer', text: text });
		S.local = [];
		renderAll();
		el.body.appendChild(pending);
		scrollEnd();
		el.input.value = '';
		autoGrow();
		var id = uuid();
		ensureConv().then(function () {
			return api('POST', 'widget/conversations/' + S.key + '/messages', { text: text, intent: intent, client_uuid: id, after: S.lastId });
		}).then(function (res) { apply(res); })
			.catch(function (e) { pending.remove(); el.input.value = text; showError(e.message); })
			.then(function () { S.sending = false; el.send.disabled = false; });
	}

	function ensureConv() {
		if (S.key) return Promise.resolve(S.key);
		return api('POST', 'widget/conversations', { page_url: location.href }).then(function (r) {
			S.key = r.key; store('aia_key', r.key); return r.key;
		});
	}

	// ── Sync with the server ─────────────────────────────────────────────────
	function apply(res) {
		if (!res) return;
		var fresh = false;
		(res.messages || []).forEach(function (m) {
			if (m.id > S.lastId) { S.messages.push(m); S.lastId = m.id; fresh = true; if (S.loaded && !S.open && m.from === 'staff') S.unread++; }
		});
		if (res.conversation) {
			var was = S.conv && S.conv.status;
			S.conv = res.conversation;
			store('aia_handoff', S.conv.status === 'handoff' ? '1' : null);
			if (was !== S.conv.status) renderQuick();
		}
		if (res.availability) { S.avail = res.availability; renderStatus(); }
		if (fresh) { S.lastFresh = Date.now(); S.local = []; renderAll(); }
		S.loaded = true;
		renderBanner();
		renderBadge();
		schedule();
	}

	function poll() {
		if (!S.key || S.polling) return Promise.resolve();
		S.polling = true;
		return api('GET', 'widget/conversations/' + S.key + '/messages?after=' + S.lastId).then(apply).catch(function (e) {
			if (e.status === 404) { resetChat(); }
		}).then(function () { S.polling = false; });
	}

	/** Poll only while a chat is with the team: 3 s, slowing to 10 s when quiet, 15 s when minimised. */
	function schedule(delay) {
		clearTimeout(S.timer);
		if (!S.key || !S.conv || S.conv.status !== 'handoff' || document.hidden) return;
		if (delay === undefined) {
			var quiet = Date.now() - (S.lastFresh || 0) > 60000;
			delay = !S.open ? 15000 : (quiet ? 10000 : 3000);
		}
		S.timer = setTimeout(function () { poll(); }, delay);
	}

	function refreshStatus() {
		if (S.key) return poll();
		return api('GET', 'widget/status?lang=' + S.lang).then(function (a) { S.avail = a; renderStatus(); }).catch(function () {});
	}

	function resetChat() {
		S.key = null; S.messages = []; S.lastId = 0; S.conv = null; S.local = [];
		store('aia_key', null); store('aia_handoff', null);
		renderQuick(); renderAll();
	}

	function renderBadge() {
		var b = launcher && launcher.querySelector('.aia-badge');
		if (!b) return;
		b.textContent = S.unread > 9 ? '9+' : String(S.unread);
		b.style.display = S.unread > 0 && !S.open ? 'block' : 'none';
	}

	function toggle(open) {
		S.open = open === undefined ? !S.open : !!open;
		el.panel.classList.toggle('on', S.open);
		store('aia_open', S.open ? '1' : null);
		if (S.open) {
			S.unread = 0;
			refreshStatus();
			setTimeout(function () { el.input.focus(); }, 50);
		} else if (launcher) {
			launcher.focus();
		}
		renderBadge();
		schedule();
	}

	/** The page's language wins when it changed since the last page (site switched EN ↔ AR); otherwise the customer's choice. */
	function pageLang() {
		var page = (document.documentElement.lang || '').toLowerCase().indexOf('ar') === 0 ? 'ar' : (document.documentElement.lang ? 'en' : cfg.siteLang);
		if (store('aia_page_lang') !== page) { store('aia_page_lang', page); store('aia_lang', page); }
		return store('aia_lang') || page;
	}

	// ── Public ───────────────────────────────────────────────────────────────
	window.AIAWidget = {
		mount: function (config, shadowRoot, launcherBtn, open) {
			cfg = config; root = shadowRoot; launcher = launcherBtn;
			S = {
				lang: pageLang(),
				key: store('aia_key'), messages: [], local: [], lastId: 0, conv: null, avail: null,
				mode: 'text', open: false, unread: 0, timer: null, sending: false, polling: false
			};
			build();
			applyLang();
			if (S.key) poll(); else refreshStatus();
			if (open) toggle(true);
		},
		toggle: toggle
	};
})();
