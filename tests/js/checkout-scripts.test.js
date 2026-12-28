/**
 * Runs the built checkout scripts against a small fake checkout page.
 *
 * Build first, then: node --test tests/js/checkout-scripts.test.js
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ENDPOINT = 'https://store.test/wp-json/cartbay/v1/capture';
const PENDING = 'cartbay_pending_withdrawals:' + ENDPOINT;

const settle = async () => {
	for (let i = 0; i < 30; i++) {
		await new Promise((resolve) => setImmediate(resolve));
	}
};

function storage() {
	const data = new Map();
	return {
		getItem: (key) => (data.has(key) ? data.get(key) : null),
		setItem: (key, value) => data.set(key, String(value)),
		removeItem: (key) => data.delete(key),
	};
}

/**
 * A server that saves and deletes carts by ID and token, like CaptureRoute.
 */
class Server {
	constructor() {
		this.carts = new Map();
		this.nextId = 1;
		this.requests = [];
		this.deleteFails = null;
		this.refuse = false;
		this.hold = null;
	}

	async handle(body, headers) {
		this.requests.push({ body, headers });

		if (!body.consent) {
			if (this.deleteFails) {
				return this.deleteFails();
			}
			const owned = this.carts.get(body.session_id) === body.capture_token;
			if (owned) {
				this.carts.delete(body.session_id);
			}
			return { status: 200, json: { success: true, deleted: owned } };
		}

		if (this.refuse) {
			return { status: 429, json: { code: 'rate_limited' } };
		}

		let answer;
		if (body.session_id && this.carts.get(body.session_id) === body.capture_token) {
			answer = { status: 201, json: { success: true, session_id: body.session_id } };
		} else {
			const id = this.nextId++;
			this.carts.set(id, 'token-' + id);
			answer = { status: 201, json: { success: true, session_id: id, capture_token: 'token-' + id } };
		}
		if (this.hold) {
			await this.hold;
		}
		return answer;
	}

	count(consent) {
		return this.requests.filter((request) => request.body.consent === consent).length;
	}
}

/**
 * Load one built script into a fresh page.
 */
function openPage(script, server, stores, { checked = false, endpoint = ENDPOINT } = {}) {
	const listeners = {};
	const timers = [];
	const on = (type, handler) => (listeners[type] = listeners[type] || []).push(handler);
	const email = { type: 'email', value: 'buyer@example.com', addEventListener: on };
	const box = { type: 'checkbox', checked, addEventListener: on };
	const isBlock = script === 'cartbay-block';

	const elements = isBlock
		? { 'contact-cartbay-marketing-consent': box }
		: {
			billing_email: email,
			billing_email_field: { parentNode: { insertBefore() {} } },
			'cartbay-consent': box,
			'cartbay-consent-wrapper': {},
		};

	const fetch = async (url, options) => {
		assert.equal(url, endpoint);
		const { status, json } = await server.handle(JSON.parse(options.body), options.headers);
		return { status, ok: status < 400, json: async () => json };
	};
	const apiFetch = async ({ path: route, data, headers }) => {
		if (route) {
			return { items: [] };
		}
		const { status, json } = await server.handle(data, headers);
		if (status >= 400) {
			throw json;
		}
		return json;
	};

	const window = {
		localStorage: stores.local,
		fetch,
		wp: { apiFetch },
		setTimeout: (handler, delay) => timers.push({ handler, delay }),
	};
	const context = {
		window,
		fetch,
		sessionStorage: stores.session,
		document: {
			readyState: 'complete',
			body: {},
			getElementById: (id) => elements[id] || null,
			querySelector: () => email,
			addEventListener: on,
		},
		MutationObserver: class {
			observe() {}
		},
		cartbayCapture: { endpoint,nonce: 'page-nonce', cart: {}, settings: {} },
	};
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../assets/js', script + '.js'), 'utf8'), context);

	return {
		email,
		async tick(value) {
			box.checked = value;
			listeners.change.forEach((handler) => handler({ target: box }));
			await settle();
		},
		async leaveEmail() {
			(listeners.blur || listeners.focusout).forEach((handler) => handler({ target: email }));
			await settle();
		},
		async runTimers() {
			const due = timers.splice(0);
			due.forEach((timer) => timer.handler());
			await settle();
			return due.map((timer) => timer.delay);
		},
	};
}

const newStores = () => ({ local: storage(), session: storage() });

for (const script of ['cartbay-capture', 'cartbay-block']) {
	test(script + ': unticking deletes the cart without sending a nonce', async () => {
		const server = new Server();
		const stores = newStores();
		const page = openPage(script, server, stores);

		await page.tick(true);
		assert.equal(server.carts.size, 1);
		await page.tick(false);

		assert.equal(server.carts.size, 0);
		assert.equal('X-WP-Nonce' in server.requests.at(-1).headers, false);
		assert.equal(stores.local.getItem(PENDING), null);
	});

	for (const [name, failure] of Object.entries({
		'a network error': () => {
			throw new Error('offline');
		},
		'the rate limit': () => ({ status: 429, json: { code: 'rate_limited' } }),
	})) {
		test(script + ': a withdrawal that met ' + name + ' is sent on the next page load', async () => {
			const server = new Server();
			const stores = newStores();
			const page = openPage(script, server, stores);
			await page.tick(true);

			server.deleteFails = failure;
			await page.tick(false);
			assert.equal(server.carts.size, 1);
			assert.notEqual(stores.local.getItem(PENDING), null);

			server.deleteFails = null;
			openPage(script, server, { local: stores.local, session: storage() });
			await settle();

			assert.equal(server.carts.size, 0);
			assert.equal(stores.local.getItem(PENDING), null);
		});
	}

	test(script + ': another shop on the same domain leaves a pending withdrawal alone', async () => {
		const server = new Server();
		const other = new Server();
		const stores = newStores();
		const page = openPage(script, server, stores);
		await page.tick(true);
		server.deleteFails = () => ({ status: 500, json: {} });
		await page.tick(false);

		const endpoint = 'https://store.test/shop-b/wp-json/cartbay/v1/capture';
		openPage(script, other, { local: stores.local, session: storage() }, { endpoint });
		await settle();
		assert.equal(other.count(false), 0);

		server.deleteFails = null;
		openPage(script, server, { local: stores.local, session: storage() });
		await settle();
		assert.equal(server.carts.size, 0);
	});

	test(script + ': retries on one page are bounded', async () => {
		const server = new Server();
		const page = openPage(script, server, newStores());
		await page.runTimers();
		await page.tick(true);
		server.deleteFails = () => ({ status: 500, json: {} });
		await page.tick(false);

		const delays = [];
		for (let i = 0; i < 6; i++) {
			delays.push(...(await page.runTimers()));
		}

		assert.deepEqual(delays, [2000, 10000, 60000]);
		assert.equal(server.count(false), 4);
	});

	test(script + ': a late delete leaves the cart saved after ticking again', async () => {
		const server = new Server();
		const page = openPage(script, server, newStores());
		await page.runTimers();
		await page.tick(true);
		server.deleteFails = () => ({ status: 500, json: {} });
		await page.tick(false);
		await page.tick(true);
		assert.deepEqual([...server.carts.keys()], [1, 2]);

		server.deleteFails = null;
		await page.runTimers();

		assert.deepEqual([...server.carts.keys()], [2]);
	});

	test(script + ': unticking and ticking again during a save ends with one new cart', async () => {
		const server = new Server();
		const stores = newStores();
		const page = openPage(script, server, stores);
		await page.tick(true);

		// An update of cart 1 is on its way when the shopper changes their mind twice.
		let release;
		server.hold = new Promise((resolve) => (release = resolve));
		page.email.value = 'second@example.com';
		await page.leaveEmail();
		await page.tick(false);
		await page.tick(true);
		server.hold = null;
		release();
		await settle();

		assert.deepEqual([...server.carts.keys()], [2]);
		assert.equal(stores.session.getItem('cartbay_session_id'), '2');
	});

	test(script + ': unticking during the first save removes that cart', async () => {
		const server = new Server();
		const page = openPage(script, server, newStores());
		let release;
		server.hold = new Promise((resolve) => (release = resolve));
		await page.tick(true);
		await page.tick(false);
		release();
		await settle();

		assert.equal(server.carts.size, 0);
	});

	test(script + ': a refused email is not asked again, another one is', async () => {
		const server = new Server();
		server.refuse = true;
		const page = openPage(script, server, newStores());
		await page.tick(true);
		await page.leaveEmail();
		await page.leaveEmail();
		await page.tick(false);
		await page.tick(true);
		assert.equal(server.count(true), 1);

		page.email.value = 'other@example.com';
		await page.leaveEmail();
		assert.equal(server.count(true), 2);
	});
}
