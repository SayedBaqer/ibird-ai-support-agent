/* iBird AI Support Agent — launcher. Loads the full chat (widget.js) only when needed. */
(function () {
	'use strict';
	var cfg = window.AIA_CFG;
	if (!cfg || !document.body || document.getElementById('aia-host')) return;

	function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { return null; } }

	var page = (document.documentElement.lang || '').toLowerCase().indexOf('ar') === 0 ? 'ar' : (document.documentElement.lang ? 'en' : cfg.siteLang);
	var lang = store('aia_page_lang') === page ? (store('aia_lang') || page) : page;
	var host = document.createElement('div');
	host.id = 'aia-host';
	document.body.appendChild(host);
	var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

	var side = cfg.position === 'left' ? 'left' : 'right';
	var style = document.createElement('style');
	style.textContent =
		':host{all:initial}' +
		'.aia-launch{position:fixed;bottom:20px;' + side + ':20px;z-index:2147483000;width:58px;height:58px;border-radius:50%;border:0;cursor:pointer;' +
		'background:' + cfg.color + ';color:#fff;box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;align-items:center;justify-content:center;padding:0}' +
		'.aia-launch:focus-visible{outline:3px solid #fff;outline-offset:2px}' +
		'.aia-launch svg{width:28px;height:28px}' +
		'.aia-badge{position:absolute;top:-2px;' + (side === 'left' ? 'right' : 'left') + ':-2px;min-width:20px;height:20px;border-radius:10px;background:#d93025;color:#fff;' +
		'font:700 12px/20px system-ui,sans-serif;text-align:center;padding:0 5px;display:none}' +
		'@media print{.aia-launch{display:none}}';
	root.appendChild(style);

	var btn = document.createElement('button');
	btn.className = 'aia-launch';
	btn.type = 'button';
	btn.setAttribute('aria-label', (cfg.strings[lang] || cfg.strings.en).open_chat);
	btn.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3C6.5 3 2 6.9 2 11.7c0 2.4 1.1 4.6 3 6.2L4.3 21l3.8-1.9c1.2.4 2.5.6 3.9.6 5.5 0 10-3.9 10-8.7S17.5 3 12 3zm-4 9.9a1.2 1.2 0 110-2.4 1.2 1.2 0 010 2.4zm4 0a1.2 1.2 0 110-2.4 1.2 1.2 0 010 2.4zm4 0a1.2 1.2 0 110-2.4 1.2 1.2 0 010 2.4z"/></svg><span class="aia-badge"></span>';
	root.appendChild(btn);

	var loading = false;
	function load(open) {
		if (window.AIAWidget) { window.AIAWidget.toggle(open); return; }
		if (loading) return;
		loading = true;
		var s = document.createElement('script');
		s.src = cfg.script;
		s.async = true;
		s.onload = function () { window.AIAWidget.mount(cfg, root, btn, open); };
		s.onerror = function () { loading = false; };
		document.head.appendChild(s);
	}
	btn.addEventListener('click', function () { load(true); });

	// Keep an ongoing chat with the team alive across page views.
	if (store('aia_key') && (store('aia_handoff') === '1' || store('aia_open') === '1')) load(store('aia_open') === '1');
})();
