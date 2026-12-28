/**
 * CartBay Capture — Classic Checkout
 *
 * Renders a consent checkbox below the billing email field and
 * sends a capture request when a valid email + consent is present.
 */

import { createWithdrawals } from '../shared/withdrawals';

(function () {
	'use strict';

	if (
		typeof cartbayCapture === 'undefined' ||
		! cartbayCapture.endpoint
	) {
		return;
	}

	var consentText =
		cartbayCapture.settings &&
		cartbayCapture.settings.consent_text
			? cartbayCapture.settings.consent_text
			: 'Save my email to recover my cart if I leave.';

	var consentDefaultState =
		cartbayCapture.settings &&
		cartbayCapture.settings.consent_default_state
			? cartbayCapture.settings.consent_default_state
			: 'unchecked';

	var lastCapturedEmail = '';
	var captureInFlight = false;
	var prefilledCaptureSent = false;

	// Counts withdrawals, so a capture answered after one is recognised.
	var withdrawalCount = 0;
	var refusedEmail = '';
	var refusedUntil = 0;
	var withdrawals = createWithdrawals(cartbayCapture.endpoint, 'classic');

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
	 * Get the REST nonce localized alongside the capture endpoint.
	 */
	function getNonce() {
		return cartbayCapture.nonce ? cartbayCapture.nonce : '';
	}

	/**
	 * Get the current billing email value.
	 */
	function getEmail() {
		var emailField = document.getElementById('billing_email');

		return emailField && emailField.value ? emailField.value.trim() : '';
	}

	/**
	 * Create and insert the consent checkbox.
	 */
	function createConsentCheckbox() {
		var emailWrapper = document.getElementById('billing_email_field');
		if (!emailWrapper || document.getElementById('cartbay-consent-wrapper')) {
			return;
		}

		var wrapper = document.createElement('div');
		wrapper.id = 'cartbay-consent-wrapper';
		wrapper.className = 'form-row form-row-wide';
		wrapper.style.marginBottom = '12px';

		var label = document.createElement('label');
		label.className = 'woocommerce-form__label woocommerce-form__label-for-checkbox checkbox';

		var checkbox = document.createElement('input');
		checkbox.type = 'checkbox';
		checkbox.id = 'cartbay-consent';
		checkbox.className = 'woocommerce-form__input woocommerce-form__input-checkbox input-checkbox';
		checkbox.name = 'cartbay_consent';
		checkbox.value = '1';
		// Only the exact literal 'checked' pre-ticks the box; anything else
		// leaves consent to be given explicitly.
		checkbox.checked = consentDefaultState === 'checked';

		var span = document.createElement('span');
		span.textContent = consentText;

		label.appendChild(checkbox);
		label.appendChild(document.createTextNode(' '));
		label.appendChild(span);
		wrapper.appendChild(label);

		emailWrapper.parentNode.insertBefore(wrapper, emailWrapper.nextSibling);
	}

	/**
	 * Send capture request.
	 */
	function sendCapture(email) {
		var checkbox = document.getElementById('cartbay-consent');

		if (!checkbox) {
			return;
		}

		if (!email || !checkbox.checked || !isValidEmail(email)) {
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
		var requestToken = getStoredToken();
		var requestCount = withdrawalCount;

		var data = {
			email: email,
			consent: true,
			source: 'classic',
			cart: cartbayCapture.cart || {},
			session_id: getStoredSessionId(),
			capture_token: requestToken,
		};

		fetch(cartbayCapture.endpoint, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': getNonce(),
			},
			credentials: 'same-origin',
			body: JSON.stringify(data),
		}).then(function (response) {
			return response.json();
		}).then(function (json) {
			if (json && json.success && json.session_id) {
				var token = json.capture_token || requestToken;
				var currentBox = document.getElementById('cartbay-consent');

				// Consent was withdrawn while the request was in flight, so this
				// cart goes, even if the box has been ticked again since.
				if (requestCount !== withdrawalCount || (currentBox && !currentBox.checked)) {
					withdrawals.add(json.session_id, token);
					return;
				}

				storeSessionId(json.session_id);
				if (token) {
					storeToken(token);
				}

				lastCapturedEmail = email;
			} else if (json && json.code === 'rate_limited') {
				rememberRefusal(email);
			}
		}).catch(function () {
			// Silent fail — don't block checkout.
		}).finally(function () {
			captureInFlight = false;

			// Ticked again during the request: save the cart anew.
			if (requestCount !== withdrawalCount) {
				sendCapture(getEmail());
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
	 * Capture after email blur when consent is currently checked.
	 */
	function captureAfterEmailBlur() {
		var checkbox = document.getElementById('cartbay-consent');

		if (!checkbox || !checkbox.checked) {
			return;
		}

		sendCapture(getEmail());
	}

	/**
	 * Capture or delete when consent changes.
	 */
	function onConsentChange() {
		var checkbox = document.getElementById('cartbay-consent');

		if (!checkbox) {
			return;
		}

		if (checkbox.checked) {
			sendCapture(getEmail());
			return;
		}

		deleteCapture();
	}

	/**
	 * Capture a prefilled checkout email without requiring field interaction.
	 */
	function capturePrefilledEmail() {
		if (prefilledCaptureSent || isRestoredSession()) {
			return;
		}

		var checkbox = document.getElementById('cartbay-consent');
		var email = getEmail();

		if (!checkbox || !checkbox.checked || !isValidEmail(email)) {
			return;
		}

		prefilledCaptureSent = true;
		sendCapture(email);
	}

	/**
	 * Initialise capture events.
	 */
	function init() {
		withdrawals.flush();
		createConsentCheckbox();

		var emailField = document.getElementById('billing_email');
		if (emailField) {
			emailField.addEventListener('blur', captureAfterEmailBlur);
		}

		var checkbox = document.getElementById('cartbay-consent');
		if (checkbox) {
			checkbox.addEventListener('change', onConsentChange);
		}

		[0, 300, 1000].forEach(function (delay) {
			window.setTimeout(capturePrefilledEmail, delay);
		});
	}

	// Initialise when DOM is ready.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
