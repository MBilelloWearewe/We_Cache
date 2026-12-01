/**
 * We Cache — apply the stylesheets a strict CSP let us defer (G7.2).
 *
 * The async-CSS optimizer normally swaps a stylesheet's `media` back to its real
 * value with an inline `onload` handler. A Content-Security-Policy whose
 * `script-src` does not allow `'unsafe-inline'` forbids that handler, and a
 * stylesheet left on `media="print"` is an unstyled page. This loader is the
 * external version of the same swap: the optimizer marks each deferred sheet
 * with `data-we-cache="defer-css"` and the real value of `media` in
 * `data-we-cache-media`, and adds one `<script src="…/css-loader.js" defer>`.
 *
 * Why assigning `onload` from here is allowed: CSP blocks inline event-handler
 * *attributes* in the markup, not a handler a permitted external script
 * installs. Nothing is evaluated: no dynamic code, no `eval`, no Function
 * constructor, and the document is never re-opened for writing.
 *
 * Order matters and is safe by construction: the `sheet` check runs before the
 * handler is installed, and a `load` event cannot fire in the middle of this
 * script — if the browser has not built the CSSOM yet, the event is still
 * queued and will call the handler we just set.
 *
 * License: GPL-2.0-or-later.
 */
(function (window, document) {
	'use strict';

	var SELECTOR = 'link[data-we-cache="defer-css"]';
	var ATTRIBUTE = 'data-we-cache-media';
	var MARKER = 'weCacheCss';

	if (window[MARKER]) {
		return;
	}

	/**
	 * Puts `media` back to the value the optimizer saved, and never twice.
	 */
	function swap(link) {
		var media = link.getAttribute(ATTRIBUTE);

		link.onload = null;
		link.media = media && media !== 'print' ? media : 'all';
	}

	/**
	 * Swaps now when the stylesheet already arrived, or on its load event.
	 */
	function watch(link) {
		if (link.sheet) {
			swap(link);

			return;
		}

		link.onload = function () {
			swap(link);
		};
	}

	function start() {
		var links = document.querySelectorAll(SELECTOR);

		for (var i = 0; i < links.length; i++) {
			watch(links[i]);
		}
	}

	window[MARKER] = { swap: swap, run: start };

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}
})(window, document);
