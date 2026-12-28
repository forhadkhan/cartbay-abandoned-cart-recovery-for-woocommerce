/**
 * CartBay consent withdrawals
 *
 * Remembers which saved carts still have to be deleted, across reloads and tabs,
 * until the server has answered. Each entry names one saved cart and carries its
 * own token, so a late delete can never touch a cart that was saved afterwards.
 */

var STORAGE_PREFIX = 'cartbay_pending_withdrawals:';
var RETRY_DELAYS = [2000, 10000, 60000];

// The longest retention setting: the server has deleted the cart itself by then.
var MAX_AGE = 90 * 24 * 60 * 60 * 1000;

/**
 * Create the withdrawal queue for one checkout script.
 *
 * @param {string} endpoint Capture endpoint URL.
 * @param {string} source   Checkout type: 'classic' or 'block'.
 * @return {{add: Function, flush: Function}} Queue.
 */
export function createWithdrawals(endpoint, source) {
	// Shops in subdirectories of one domain share localStorage, and another shop
	// would report a cart it does not know as deleted.
	var storageKey = STORAGE_PREFIX + endpoint;
	// Used alone when the browser blocks storage.
	var memory = [];
	var sending = {};
	var attempt = 0;
	var timer = null;

	function readStored() {
		try {
			var stored = JSON.parse(window.localStorage.getItem(storageKey));

			return Array.isArray(stored) ? stored : [];
		} catch (e) {
			return [];
		}
	}

	function write(entries) {
		memory = entries;
		try {
			if (entries.length) {
				window.localStorage.setItem(storageKey, JSON.stringify(entries));
			} else {
				window.localStorage.removeItem(storageKey);
			}
		} catch (e) {
			// The copy in memory still serves this page.
		}
	}

	/**
	 * Read the pending entries. Storage is read every time, because another tab
	 * may have changed it.
	 */
	function read() {
		var seen = {};

		return readStored().concat(memory).filter(function (entry) {
			var valid = entry && entry.id && entry.token && Date.now() - entry.at < MAX_AGE;

			if (!valid || seen[entry.id]) {
				return false;
			}
			seen[entry.id] = true;

			return true;
		});
	}

	function remove(done) {
		write(read().filter(function (entry) {
			return entry.id !== done.id || entry.at !== done.at;
		}));
	}

	function retryLater() {
		if (timer || attempt >= RETRY_DELAYS.length) {
			return;
		}

		timer = window.setTimeout(function () {
			timer = null;
			flush();
		}, RETRY_DELAYS[attempt]);
		attempt++;
	}

	function send(entry) {
		// The time is part of the key: a cart queued again needs a second delete.
		var key = entry.id + ':' + entry.at;

		if (sending[key]) {
			return;
		}
		sending[key] = true;

		// No nonce on purpose: WordPress refuses a request that carries an expired
		// one, and the token already proves which cart may be deleted.
		window.fetch(endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			keepalive: true,
			body: JSON.stringify({
				consent: false,
				source: source,
				session_id: entry.id,
				capture_token: entry.token,
			}),
		}).then(function (response) {
			return response.json();
		}).then(function (json) {
			delete sending[key];

			// Success also covers a cart that was already gone. Anything else
			// (rate limit, server error, a firewall page) is tried again.
			if (json && json.success) {
				remove(entry);
			} else {
				retryLater();
			}
		}).catch(function () {
			delete sending[key];
			retryLater();
		});
	}

	/**
	 * Send every pending withdrawal now.
	 */
	function flush() {
		read().forEach(send);
	}

	/**
	 * Queue the deletion of one saved cart and try it at once.
	 *
	 * @param {number} id    Session ID.
	 * @param {string} token Capture token of that session.
	 */
	function add(id, token) {
		// Without the token there is nothing this browser can prove it owns.
		if (!id || !token) {
			return;
		}

		write(read().filter(function (entry) {
			return entry.id !== id;
		}).concat([{ id: id, token: token, at: Date.now() }]));
		attempt = 0;
		flush();
	}

	return { add: add, flush: flush };
}
