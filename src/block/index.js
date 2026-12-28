/**
 * CartBay Capture — Block Checkout
 *
 * Listens for the marketing consent field change in the block checkout
 * and sends a capture request when email + consent are present.
 */

import apiFetch from '@wordpress/api-fetch';
import { createWithdrawals } from '../shared/withdrawals';

(function () {
	'use strict';

	var lastCapturedEmail = '';
	var captureInFlight = false;
	var prefilledCaptureSent = false;

	// Counts withdrawals, so a capture answered after one is recognised.
	var withdrawalCount = 0;
	var refusedEmail = '';
	var refusedUntil = 0;

	/**
	 * Get the cart data from the localized script.
	 */
	function getCartData() {
		if (typeof cartbayCapture !== 'undefined' && cartbayCapture.cart) {
			return cartbayCapture.cart;
		}
		return { hash: '', total: '0', currency: '', items: [] };
	}

	/**
	 * Convert the Store API cart response into a restore-safe payload.
	 *
	 * @param {Object} cart Store API cart response.
	 * @return {Object} CartBay cart payload.
	 */
	function normalizeStoreCart(cart) {
		if (!cart || !Array.isArray(cart.items)) {
			return getCartData();
		}
		var total = '0';
		if (cart.totals && cart.totals.total_price) {
			var minorUnit = parseInt(cart.totals.currency_minor_unit, 10);
			var divisor = Number.isFinite(minorUnit) ? Math.pow(10, minorUnit) : 100;
			total = parseFloat(cart.totals.total_price) / divisor;
		}

		return {
			hash: cart.items.map(function (item) {
				return item.key || '';
			}).join('|'),
			total: total,
			currency: cart.totals && cart.totals.currency_code ? cart.totals.currency_code : '',
			cart_item_count: cart.items_count || cart.items.length,
			items: cart.items.map(function (item) {
				var variation = {};
				if (Array.isArray(item.variation)) {
					item.variation.forEach(function (attribute) {
						if (attribute && attribute.attribute && attribute.value) {
							variation['attribute_' + attribute.attribute] = attribute.value;
						}
					});
				}

				return {
					product_id: item.id || 0,
					variation_id: 0,
					quantity: item.quantity || 1,
					variation: variation,
					cart_item_data: {},
					product_name: item.name || '',
				};
			}),
		};
	}

	/**
	 * Get the current Store API cart when available.
	 *
	 * @return {Promise<Object>} CartBay cart payload.
	 */
	function getCurrentCartData() {
		return apiFetch({ path: '/wc/store/v1/cart' })
			.then(normalizeStoreCart)
			.catch(function () {
				return getCartData();
			});
	}

	/**
	 * Get the capture endpoint.
	 */
	function getEndpoint() {
		if (typeof cartbayCapture !== 'undefined' && cartbayCapture.endpoint) {
			return cartbayCapture.endpoint;
		}
		return '/wp-json/cartbay/v1/capture';
	}

	/**
	 * Check whether the checkout belongs to an existing restored CartBay session.
	 */
	function isRestoredSession() {
		return !! (
			typeof cartbayCapture !== 'undefined' &&
			cartbayCapture.restored_session
		);
	}

	/**
	 * Validate an email enough to avoid sending obviously incomplete autofill values.
	 *
	 * @param {string} email Customer email.
	 * @return {boolean} Whether the value looks like an email address.
	 */
	function isValidEmail(email) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
	}

	/**
	 * Get the REST nonce localized alongside the capture endpoint.
	 */
	function getNonce() {
		if (typeof cartbayCapture !== 'undefined' && cartbayCapture.nonce) {
			return cartbayCapture.nonce;
		}
		return '';
	}

	/**
	 * Get stored session ID from sessionStorage.
	 */
	function getStoredSessionId() {
		try {
			return parseInt(sessionStorage.getItem('cartbay_session_id'), 10) || 0;
		} catch (e) {
			return 0;
		}
	}

	/**
	 * Store session ID in sessionStorage.
	 */
	function storeSessionId(id) {
		try {
			sessionStorage.setItem('cartbay_session_id', id);
		} catch (e) {
			// Ignore storage errors.
		}
	}

	/**
	 * Clear stored session ID from sessionStorage.
	 */
	function clearStoredSessionId() {
		try {
			sessionStorage.removeItem('cartbay_session_id');
		} catch (e) {
			// Ignore storage errors.
		}
	}

	/**
	 * Get the per-session ownership token from sessionStorage.
	 */
	function getStoredToken() {
		try {
			return sessionStorage.getItem('cartbay_capture_token') || '';
		} catch (e) {
			return '';
		}
	}

	/**
	 * Store the per-session ownership token in sessionStorage.
	 */
	function storeToken(token) {
		try {
			sessionStorage.setItem('cartbay_capture_token', token);
		} catch (e) {
			// Ignore storage errors.
		}
	}

	/**
	 * Clear the stored session ID and its ownership token together.
	 */
	function clearStoredSession() {
		clearStoredSessionId();
		try {
			sessionStorage.removeItem('cartbay_capture_token');
		} catch (e) {
			// Ignore storage errors.
		}
	}

	/**
	 * Whether the shopper has unticked the consent box. A box that is not in the
	 * page (the block is re-rendering) does not count as withdrawal.
	 *
	 * @return {boolean} True when the box exists and is unticked.
	 */
	function isConsentWithdrawn() {
		var consentBox = findConsentCheckbox();

		return !! consentBox && !consentBox.checked;
	}

	/**
	 * Send a capture request.
	 *
	 * @param {string}  email   Customer email.
	 * @param {boolean} consent Whether consent was given.
	 */
	function sendCapture(email, consent) {
		if (!email || !consent || !isValidEmail(email)) {
			return;
		}

		if (email === lastCapturedEmail) {
			return;
		}

		// Refused a moment ago: asking again gets the same answer.
		if (email === refusedEmail && Date.now() < refusedUntil) {
			return;
		}

		if (captureInFlight) {
			return;
		}

		captureInFlight = true;

		// Kept because withdrawing consent mid-request clears storage, and an
		// update response does not repeat the token.
		var requestToken = '';
		var requestCount = withdrawalCount;

		getCurrentCartData().then(function (cartData) {
			// Withdrawn while the cart was loading: send nothing.
			if (isConsentWithdrawn()) {
				return null;
			}

			requestToken = getStoredToken();
			requestCount = withdrawalCount;

			return apiFetch({
				url: getEndpoint(),
				method: 'POST',
				headers: { 'X-WP-Nonce': getNonce() },
				data: {
					email: email,
					consent: true,
					source: 'block',
					cart: cartData,
					session_id: getStoredSessionId(),
					capture_token: requestToken,
				},
			});
		}).then(function (json) {
			if (json && json.success && json.session_id) {
				var token = json.capture_token || requestToken;

				// Consent was withdrawn while the request was in flight, so this
				// cart goes, even if the box has been ticked again since.
				if (requestCount !== withdrawalCount || isConsentWithdrawn()) {
					withdrawals.add(json.session_id, token);
					return;
				}

				storeSessionId(json.session_id);
				if (token) {
					storeToken(token);
				}

				lastCapturedEmail = email;
			}
		}).catch(function (error) {
			// Silent fail — don't block checkout.
			if (error && error.code === 'rate_limited') {
				rememberRefusal(email);
			}
		}).finally(function () {
			var consentBox = findConsentCheckbox();

			captureInFlight = false;

			// Ticked again during the request: save the cart anew.
			if (requestCount !== withdrawalCount && consentBox && consentBox.checked) {
				onConsentChange();
			}
		});
	}

	/**
	 * Remember that the server refused an email, for as long as its limit lasts.
	 *
	 * @param {string} email Customer email.
	 */
	function rememberRefusal(email) {
		refusedEmail = email;
		refusedUntil = Date.now() + 600000;
	}

	/**
	 * Delete the current captured session after consent is withdrawn.
	 */
	function deleteCapture() {
		var sessionId = getStoredSessionId();
		var token = getStoredToken();

		withdrawalCount++;
		clearStoredSession();
		lastCapturedEmail = '';
		withdrawals.add(sessionId, token);
	}

	/**
	 * Find the consent checkbox in the block checkout.
	 * WooCommerce Block Checkout renders the field with id="contact-cartbay-marketing-consent"
	 * and name="contact_cartbay/marketing-consent".
	 */
	function findConsentCheckbox() {
		return document.getElementById('contact-cartbay-marketing-consent');
	}

	/**
	 * Find the email input in the block checkout.
	 */
	function findEmailInput() {
		return document.querySelector(
			'.wc-block-checkout__contact-fields input[type="email"], .wc-block-components-text-input input[type="email"]'
		);
	}

	/**
	 * Check if a change event target is the CartBay consent checkbox.
	 */
	function isConsentCheckbox(target) {
		if (!target || target.type !== 'checkbox') {
			return false;
		}
		var cb = findConsentCheckbox();
		return cb && target === cb;
	}

	/**
	 * Handle consent changes — capture when checked, delete when unchecked.
	 */
	function onConsentChange() {
		var emailInput = findEmailInput();
		var consentBox = findConsentCheckbox();
		var email = emailInput && emailInput.value ? emailInput.value.trim() : '';

		if (!consentBox) {
			return;
		}

		if (consentBox.checked) {
			sendCapture(email, true);
			return;
		}

		deleteCapture();
	}

	/**
	 * Capture after the shopper leaves the email field.
	 */
	function captureAfterEmailBlur(target) {
		var consentBox = findConsentCheckbox();

		if (!target || target.type !== 'email' || !consentBox || !consentBox.checked) {
			return;
		}

		sendCapture(target.value ? target.value.trim() : '', true);
	}

	/**
	 * Capture a prefilled checkout email without requiring field interaction.
	 */
	function capturePrefilledEmail() {
		if (prefilledCaptureSent || isRestoredSession()) {
			return;
		}

		var consentBox = findConsentCheckbox();
		var emailInput = findEmailInput();
		var email = emailInput && emailInput.value ? emailInput.value.trim() : '';

		if (!consentBox || !consentBox.checked || !isValidEmail(email)) {
			return;
		}

		prefilledCaptureSent = true;
		sendCapture(email, true);
	}

	/**
	 * Observe the block checkout for consent field and email changes.
	 */
	function observeCheckout() {
		withdrawals.flush();
		capturePrefilledEmail();

		document.addEventListener('change', function (e) {
			var target = e.target;

			// Consent checkbox changed.
			if (isConsentCheckbox(target)) {
				onConsentChange();
			}
		});

		document.addEventListener('focusout', function (e) {
			var target = e.target;

			if (target && target.type === 'email') {
				captureAfterEmailBlur(target);
			}
		});

		var observer = new MutationObserver(function () {
			capturePrefilledEmail();
		});

		observer.observe(document.body, {
			childList: true,
			subtree: true,
		});

		[0, 300, 1000].forEach(function (delay) {
			window.setTimeout(capturePrefilledEmail, delay);
		});
	}

	var withdrawals = createWithdrawals(getEndpoint(), 'block');

	// Initialise.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', observeCheckout);
	} else {
		observeCheckout();
	}
})();
