/**
 * Blicks Connect preview picker. Printed only on a signed draft preview link (see
 * src/Preview/Picker.php).
 *
 * Lets an app that frames the preview, on this same computer, point at a Blicks block and try new
 * wording in place. It answers only the window that frames the page, and only when that window is
 * on 127.0.0.1, localhost or [::1]. It reports which block was clicked (its id, its kind, its first
 * words) and what wording was typed into a block, and can swap a block's plain wording in the open
 * page to show a change. It saves nothing and sends nothing anywhere else. What it draws sits in
 * one custom element with a closed shadow root laid over the page: the page's own blocks are never
 * wrapped or restyled.
 *
 * The message protocol is Blicks Design's: messages in carry `source: 'blicks-design'`, messages
 * out `source: 'blicks-design-frame'`.
 */
(function () {
	if (window.parent === window || !window.customElements || customElements.get('blicks-design-layer')) { return; }
	var APP = 'blicks-design', FRAME = 'blicks-design-frame';
	var LOCAL = /^https?:\/\/(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/;
	var ID = /^bl-([0-9a-f]{8})$/;
	var origin = '', mode = '', layer = null, hovered = null, editing = null, queued = false;
	// Wording changed in the page but not saved: block id -> the element holding it and what it read.
	var pending = new Map();

	function say(type, ref) {
		if (origin) { window.parent.postMessage({ source: FRAME, type: type, ref: ref || null, can: ['pick', 'edit'] }, origin); }
	}
	function tidy(text) { return String(text).replace(/\s+/g, ' ').trim(); }
	function idOf(el) {
		for (var i = 0; i < el.classList.length; i++) {
			var m = ID.exec(el.classList[i]);
			if (m) { return m[1]; }
		}
		return '';
	}
	function blockAt(node) {
		for (var el = node; el && el.nodeType === 1; el = el.parentElement) {
			if (idOf(el)) { return el; }
		}
		return null;
	}
	function kindOf(el) {
		for (var i = 0; i < el.classList.length; i++) {
			var c = el.classList[i];
			if (0 === c.indexOf('bl-') && !ID.test(c) && /^bl-[a-z][a-z0-9-]*$/.test(c)) { return c.slice(3); }
		}
		return '';
	}
	function describe(el) {
		var text = (el.innerText || el.getAttribute('alt') || '').replace(/\s+/g, ' ').trim();
		if (!text) {
			var img = el.querySelector('img[alt]');
			text = img ? img.getAttribute('alt') : '';
		}
		return { id: idOf(el), block: kindOf(el), text: text.slice(0, 120) };
	}
	// The element holding a block's wording, when that wording is plain: nothing inside it to lose.
	function target(el) {
		var kind = kindOf(el);
		var t = 'button' === kind ? el.querySelector('.bl-button__label')
			: ('heading' === kind || 'text' === kind || 'list-item' === kind) ? el : null;
		return t && 0 === t.childElementCount && tidy(t.textContent) ? t : null;
	}
	function byId(id) { return /^[0-9a-f]{8}$/.test(id) ? document.querySelector('.bl-' + id) : null; }

	// Everything the app draws lives in one element with a closed shadow root, laid over the page.
	// The page's own blocks are never wrapped or restyled, so what shows is what will be saved.
	class Layer extends HTMLElement {
		constructor() {
			super();
			var root = this.attachShadow({ mode: 'closed' });
			root.innerHTML = '<style>'
				+ ':host{all:initial}'
				+ '.box{position:fixed;box-sizing:border-box;border-radius:4px;pointer-events:none}'
				+ '.box span{position:absolute;left:-2px;padding:1px 6px;border-radius:4px;color:#fff;font:500 11px/16px ui-monospace,Menlo,monospace;white-space:nowrap}'
				+ '.hover{border:2px solid #002bff;background:rgba(0,43,255,.08)}.hover span{background:#002bff}'
				+ '.hover.off{border-color:#8a8f98;background:rgba(138,143,152,.10)}.hover.off span{background:#8a8f98}'
				+ '.mark{border:2px dashed #b45309}.mark span{background:#b45309}'
				+ '.edit{border:2px solid #002bff;box-shadow:0 0 0 4px rgba(0,43,255,.15)}.edit span{background:#002bff}'
				+ '</style><div class="box hover" hidden><span></span></div><div class="marks"></div>';
			this.hoverBox = root.querySelector('.hover');
			this.marks = root.querySelector('.marks');
		}
		place(box, el, label) {
			var r = el.getBoundingClientRect();
			box.style.left = (r.left - 3) + 'px';
			box.style.top = (r.top - 3) + 'px';
			box.style.width = (r.width + 6) + 'px';
			box.style.height = (r.height + 6) + 'px';
			var tag = box.firstChild;
			tag.textContent = label;
			tag.style.top = r.top < 26 ? '2px' : '-20px';
		}
		paint() {
			if (hovered && mode && !editing) {
				var ok = 'pick' === mode || !!target(hovered);
				this.hoverBox.hidden = false;
				this.hoverBox.className = 'box hover' + (ok ? '' : ' off');
				this.place(this.hoverBox, hovered, 'pick' === mode ? (kindOf(hovered) || 'block') : ok ? 'edit text' : 'not plain text');
			} else {
				this.hoverBox.hidden = true;
			}
			this.marks.textContent = '';
			var self = this;
			pending.forEach(function (rec, id) {
				if (editing && editing.id === id) { return; }
				var box = document.createElement('div');
				box.className = 'box mark';
				box.appendChild(document.createElement('span'));
				self.place(box, rec.t, 'edited, not saved');
				self.marks.appendChild(box);
			});
			if (editing) {
				var now = document.createElement('div');
				now.className = 'box edit';
				now.appendChild(document.createElement('span'));
				this.place(now, editing.t, 'Enter to keep, Esc to cancel');
				this.marks.appendChild(now);
			}
		}
	}
	customElements.define('blicks-design-layer', Layer);

	function paint() {
		if (queued || !layer) { return; }
		queued = true;
		requestAnimationFrame(function () { queued = false; layer.paint(); });
	}
	function mount() {
		if (layer) { return; }
		layer = document.createElement('blicks-design-layer');
		layer.style.cssText = 'position:fixed!important;inset:0!important;z-index:2147483647!important;pointer-events:none!important;display:block!important;margin:0!important;padding:0!important;border:0!important;background:none!important;transform:none!important';
		document.documentElement.appendChild(layer);
		window.addEventListener('scroll', paint, true);
		window.addEventListener('resize', paint);
		document.addEventListener('mousemove', move, true);
		document.addEventListener('click', click, true);
		document.addEventListener('dblclick', dblclick, true);
		document.addEventListener('keydown', key, true);
	}

	function setMode(next) {
		mode = next;
		hovered = null;
		document.documentElement.style.cursor = 'pick' === mode ? 'crosshair' : 'edit' === mode ? 'text' : '';
		paint();
	}
	function move(e) {
		if (!mode) { return; }
		hovered = blockAt(e.target);
		paint();
	}
	function click(e) {
		if (editing) {
			// A click inside the text being edited places the caret; it must not follow a link or press a button.
			if (editing.el.contains(e.target)) { e.preventDefault(); e.stopPropagation(); }
			return;
		}
		if (!mode) { return; }
		e.preventDefault();
		e.stopPropagation();
		e.stopImmediatePropagation();
		var el = blockAt(e.target);
		if (!el) { return; }
		if ('pick' === mode) {
			var ref = describe(el);
			setMode('');
			say('picked', ref);
		} else {
			startEdit(el);
		}
	}
	function dblclick(e) {
		if (editing || mode || !origin) { return; }
		var el = blockAt(e.target);
		if (el && target(el)) {
			e.preventDefault();
			startEdit(el);
		}
	}
	function key(e) {
		if (editing) {
			e.stopPropagation();
			if ('Enter' === e.key && !e.shiftKey) { e.preventDefault(); finish(true); }
			if ('Escape' === e.key) { e.preventDefault(); finish(false); }
			return;
		}
		if (mode && 'Escape' === e.key) { setMode(''); say('cancelled'); }
	}

	function startEdit(el) {
		var t = target(el);
		if (!t) { say('locked', describe(el)); return; }
		var id = idOf(el), rec = pending.get(id);
		editing = { el: el, t: t, id: id, block: kindOf(el), before: rec ? rec.before : tidy(t.textContent), was: t.textContent };
		t.setAttribute('contenteditable', 'plaintext-only');
		if ('plaintext-only' !== t.contentEditable) { t.setAttribute('contenteditable', 'true'); }
		t.addEventListener('blur', onBlur);
		t.addEventListener('input', paint);
		t.addEventListener('paste', onPaste);
		t.focus();
		var range = document.createRange();
		range.selectNodeContents(t);
		var sel = window.getSelection();
		sel.removeAllRanges();
		sel.addRange(range);
		paint();
	}
	function onBlur() { finish(true); }
	function onPaste(e) {
		e.preventDefault();
		var text = tidy((e.clipboardData || { getData: function () { return ''; } }).getData('text/plain'));
		if (text) { document.execCommand('insertText', false, text); }
	}
	function finish(keep) {
		var now = editing;
		if (!now) { return; }
		editing = null;
		now.t.removeEventListener('blur', onBlur);
		now.t.removeEventListener('input', paint);
		now.t.removeEventListener('paste', onPaste);
		now.t.removeAttribute('contenteditable');
		var text = tidy(now.t.textContent).slice(0, 2000);
		if (!keep || !text) {
			now.t.textContent = now.was;
		} else {
			// Set as text, never as markup: whatever was typed or pasted stays words.
			now.t.textContent = text;
			if (text === now.before) { pending.delete(now.id); } else { pending.set(now.id, { t: now.t, before: now.before }); }
			say('edited', { id: now.id, block: now.block, before: now.before, text: text });
		}
		paint();
	}
	function preview(id, text) {
		var rec = pending.get(id), el = byId(id);
		var t = rec && rec.t.isConnected ? rec.t : el ? target(el) : null;
		text = tidy(text).slice(0, 2000);
		if (!t || !text) { say('locked', { id: id, block: el ? kindOf(el) : '', text: '' }); return; }
		if (!rec) { rec = { t: t, before: tidy(t.textContent) }; }
		t.textContent = text;
		pending.set(id, rec);
		var r = t.getBoundingClientRect();
		if (r.bottom < 0 || r.top > window.innerHeight) { t.scrollIntoView({ block: 'center' }); }
		paint();
	}
	function revert(id) {
		pending.forEach(function (rec, key) {
			if (!id || id === key) {
				rec.t.textContent = rec.before;
				pending.delete(key);
			}
		});
		paint();
	}

	window.addEventListener('message', function (e) {
		var d = e.data;
		if (e.source !== window.parent || !LOCAL.test(e.origin) || !d || APP !== d.source) { return; }
		origin = e.origin;
		mount();
		if ('hello' === d.type) { say('ready'); }
		if ('pick' === d.type || 'edit' === d.type) { if (editing) { finish(true); } setMode(d.type); }
		if ('cancel' === d.type) { if (editing) { finish(true); } setMode(''); }
		if ('preview' === d.type && 'string' === typeof d.id && 'string' === typeof d.text) { preview(d.id, d.text); }
		if ('revert' === d.type) { if (editing) { finish(false); } revert('string' === typeof d.id ? d.id : ''); }
	});
})();
