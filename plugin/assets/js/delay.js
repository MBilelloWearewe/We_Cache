/**
 * We Cache — delay scripts until the first interaction.
 *
 * The page carries the third-party scripts as `type="text/we-cache-delay"` with
 * their URL in `data-src` (JavaScript) or their code inline (a library's
 * bootstrap). The browser ignores them, so nothing is requested and nothing runs
 * until this loader re-creates each one, in document order:
 *
 * - after the first real interaction: keydown, mousedown, touchstart, scroll or
 *   wheel;
 * - or after `data-timeout` seconds on this tag (0 = interaction only), so a
 *   visitor who only reads still gets counted.
 *
 * Order is enforced by waiting for each script's load before creating the next:
 * tag managers, pixels and their inline configuration read each other's globals.
 * A script that fails keeps the queue moving (onerror).
 *
 * No dependencies, no dynamic code evaluation, under 2 KB minified.
 *
 * License: GPL-2.0-or-later.
 */
(function (window, document) {
	'use strict';

	var TYPE = 'text/we-cache-delay';
	var TRIGGERS = ['keydown', 'mousedown', 'touchstart', 'scroll', 'wheel'];
	var PASSIVE = { passive: true, capture: true };

	if (window.weCacheDelay) {
		return;
	}

	var timer = null;
	var started = false;
	var self = document.currentScript;
	var timeout = self ? parseInt(self.getAttribute('data-timeout') || '10', 10) : 10;

	if (isNaN(timeout)) {
		timeout = 10;
	}

	/**
	 * Re-creates the delayed script at position `index`, then the next one.
	 */
	function load(queue, index) {
		if (index >= queue.length) {
			return;
		}

		var original = queue[index];
		var src = original.getAttribute('data-src');
		var clone = document.createElement('script');
		var attributes = original.attributes;

		for (var i = 0; i < attributes.length; i++) {
			var name = attributes[i].name;

			if (name === 'type' || name === 'data-src' || name === 'async' || name === 'defer') {
				continue;
			}

			clone.setAttribute(name, attributes[i].value);
		}

		clone.type = 'text/javascript';
		clone.async = false;

		if (src) {
			clone.src = src;
			clone.onload = clone.onerror = function () {
				load(queue, index + 1);
			};
		} else {
			clone.text = original.text;
		}

		original.parentNode.replaceChild(clone, original);

		if (!src) {
			load(queue, index + 1);
		}
	}

	/**
	 * Runs the queue once. Safe to call from every trigger.
	 */
	function start() {
		if (started) {
			return;
		}

		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', start, { once: true });

			return;
		}

		started = true;

		if (timer) {
			clearTimeout(timer);
		}

		for (var i = 0; i < TRIGGERS.length; i++) {
			document.removeEventListener(TRIGGERS[i], start, PASSIVE);
		}

		load(document.querySelectorAll('script[type="' + TYPE + '"]'), 0);
	}

	function arm() {
		for (var i = 0; i < TRIGGERS.length; i++) {
			document.addEventListener(TRIGGERS[i], start, PASSIVE);
		}

		if (timeout > 0) {
			timer = setTimeout(start, timeout * 1000);
		}
	}

	window.weCacheDelay = { run: start };

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', arm, { once: true });
	} else {
		arm();
	}
})(window, document);
