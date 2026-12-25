/**
 * PressPaywall Frontend Javascript
 * Handles B2C/B2B interactive selection cards, and form verification alerts.
 */

/**
 * Format a price with thousands separators: whole Naira, two decimals for other currencies.
 */
function presspaywallFormatPrice(symbol, value) {
	var isNgn = symbol === '\u20A6' || symbol === '₦';
	return symbol + (parseFloat(value) || 0).toLocaleString(undefined, { minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2 });
}

/**
 * Ask the server to start a PayPal / Paystack / Flutterwave payment. The server prices the plan and
 * returns the reference the gateway will carry back in its webhook, so the subscription is applied
 * even if the reader closes the tab straight after paying.
 * Resolves with { reference, amount, currency }; rejects with a message for the reader.
 */
/**
 * For add-on gateways: after the gateway's popup reports success, ask the server to verify the payment
 * (presspaywall_verify_{gateway}_payment) and activate the plan. Sends the reader back to where they
 * subscribed from, or reloads the checkout with a message.
 */
function presspaywallCompletePayment(gateway, reference) {
	return new Promise(function(resolve, reject) {
		jQuery.ajax({
			url: presspaywall_vars.ajax_url,
			type: 'POST',
			data: { action: 'presspaywall_gateway_complete', gateway: gateway, reference: reference, nonce: presspaywall_vars.nonce }
		}).done(function(res) {
			if (res && res.success) {
				window.location.href = (res.data && res.data.redirect) ? res.data.redirect : window.location.pathname + '?ap_msg=' + encodeURIComponent('Payment successful! Your account is upgraded.');
				resolve(res.data);
			} else {
				reject((res && res.data && res.data.message) || 'We could not confirm the payment. If you were charged, please contact us with reference ' + reference + '.');
			}
		}).fail(function() {
			reject('We could not reach the server to confirm the payment. If you were charged, please contact us with reference ' + reference + '.');
		});
	});
}

function presspaywallStartPayment(gateway, planTier, coupon, currency) {
	return new Promise(function(resolve, reject) {
		jQuery.ajax({
			url: presspaywall_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'presspaywall_start_payment',
				gateway: gateway,
				plan_tier: planTier || 'monthly',
				coupon: coupon || '',
				currency: currency || '',
				nonce: presspaywall_vars.nonce
			}
		}).done(function(res) {
			if (res && res.success && res.data && res.data.reference) {
				res.data.amount = parseFloat(res.data.amount);
				resolve(res.data);
			} else {
				reject((res && res.data && res.data.message) || 'We could not start the payment. Please try again.');
			}
		}).fail(function() {
			reject('We could not reach the server to start the payment. Please check your connection and try again.');
		});
	});
}

// Cache-Safe Client-Side Ad Block for Premium Subscribers
(function() {
	function getCookie(name) {
		var nameEQ = name + "=";
		var ca = document.cookie.split(';');
		for (var i = 0; i < ca.length; i++) {
			var c = ca[i];
			while (c.charAt(0) == ' ') c = c.substring(1, c.length);
			if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
		}
		return null;
	}

	var isSubscribed = getCookie('ap_sub_active') === '1';
	if (isSubscribed) {
		// Mock Google AdsSense push handler to block ads gracefully
		window.adsbygoogle = window.adsbygoogle || [];
		window.adsbygoogle.push = function() {
			console.log('[PressPaywall] Google Ad push blocked client-side.');
		};

		// Define observer to strip newly injected ads or scripts
		var observer = new MutationObserver(function(mutations) {
			mutations.forEach(function(mutation) {
				mutation.addedNodes.forEach(function(node) {
					if (node.nodeType === 1) { // Element node
						// Remove ins adsbygoogle blocks
						if (node.matches('ins.adsbygoogle')) {
							node.remove();
						} else {
							var nestedIns = node.querySelector('ins.adsbygoogle');
							if (nestedIns) {
								nestedIns.remove();
							}
						}
						// Remove google adsense script tags
						if (node.matches('script[src*="pagead2.googlesyndication.com"]') || 
							node.matches('script[src*="googlesyndication.com/pagead/js/adsbygoogle.js"]')) {
							node.remove();
						}
					}
				});
			});
		});

		// Start observing page mutations once DOM starts loading
		if (document.documentElement) {
			observer.observe(document.documentElement, { childList: true, subtree: true });
		}

		// Also register DOM content loaded strip as fallback
		document.addEventListener('DOMContentLoaded', function() {
			document.querySelectorAll('ins.adsbygoogle, script[src*="pagead2.googlesyndication.com"], script[src*="googlesyndication.com/pagead/js/adsbygoogle.js"]').forEach(function(el) {
				el.remove();
			});
		});
	}
})();

// Incognito/Private Browsing Detection & Block
(function($) {
	// Detect if browser is in Incognito / Private browsing mode
	function checkPrivateMode(callback) {
		// 1. Firefox
		if ('MozAppearance' in document.documentElement.style) {
			var db = indexedDB.open("test_private_mode");
			db.onerror = function() { callback(true); };
			db.onsuccess = function() { callback(false); };
			return;
		}

		// 2. Safari (WebKit)
		var isSafari = navigator.vendor && navigator.vendor.indexOf('Apple') > -1 &&
		               navigator.userAgent &&
		               navigator.userAgent.indexOf('CriOS') === -1 &&
		               navigator.userAgent.indexOf('FxiOS') === -1;
		if (isSafari) {
			// Older WebKit database probe
			try {
				window.openDatabase('test_safari_private', '1', 'test_safari_private', 1);
			} catch (e) {
				callback(true);
				return;
			}
			// OPFS (Origin Private File System) is often restricted or behaves differently
			if (navigator.storage && navigator.storage.getDirectory) {
				navigator.storage.getDirectory().then(function() {
					callback(false);
				}).catch(function() {
					callback(true);
				});
				return;
			}
			// LocalStorage write quota test
			try {
				localStorage.setItem('__ap_safari_private_test', '1');
				localStorage.removeItem('__ap_safari_private_test');
				callback(false);
			} catch(e) {
				callback(true);
			}
			return;
		}

		// 3. Chrome / Edge / Opera (Chromium-based)
		if (navigator.storage && navigator.storage.estimate) {
			navigator.storage.estimate().then(function(estimate) {
				// Incognito has a significantly reduced quota limit (< 120MB)
				if (estimate.quota < 120 * 1024 * 1024) {
					callback(true);
				} else {
					callback(false);
				}
			}).catch(function() {
				callback(false);
			});
			return;
		}

		// Default fallback
		callback(false);
	}

	// Run check on DOM ready for guest users on protected pages
	$(document).ready(function() {
		// Check if we are on a singular post page and the user is a guest (not logged in)
		var isProtected = $('.presspaywall-high-traffic-container').length > 0 || $('.ap-paywall-locked').length > 0;
		var isGuest = typeof presspaywall_vars !== 'undefined' && !presspaywall_vars.is_logged_in;

		if (isProtected && isGuest) {
			checkPrivateMode(function(isIncognito) {
				if (isIncognito) {
					// 1. Hide the high traffic content container immediately
					$('.presspaywall-high-traffic-container').hide();
					$('.ap-paywall-locked').hide();
					
					// 2. Build the beautiful Incognito blocking overlay
					var logoUrl = presspaywall_vars.logo_url || '';
					var logoHtml = logoUrl ? '<img src="' + logoUrl + '" class="presspaywall-custom-logo" alt="Logo" style="max-height: 50px; margin-bottom: 20px; display: block; margin-left: auto; margin-right: auto; object-fit: contain;">' : '';
					
					var incognitoOverlay = $(`
						<div class="ap-incognito-backdrop" style="background: rgba(15, 23, 42, 0.95); position: fixed; top: 0; left: 0; right: 0; bottom: 0; z-index: 999999; display: flex; align-items: center; justify-content: center; box-sizing: border-box; font-family: 'Outfit', sans-serif;">
							<div class="ap-promo-modal-box" style="width: 100%; max-width: 450px; background: #ffffff; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); margin: 20px; overflow: hidden; box-sizing: border-box;">
								<div class="ap-promo-modal-content" style="padding: 30px; text-align: center; box-sizing: border-box;">
									${logoHtml}
									<div class="ap-thank-you-icon" style="font-size: 48px; margin-bottom: 12px;">🕶️</div>
									<h3 class="ap-promo-modal-title" style="margin-top: 0; font-family: 'Outfit', sans-serif; font-size: 22px; color: #0f172a; font-weight: 700; line-height: 1.3;">Private Browsing Blocked</h3>
									<p class="ap-promo-modal-text" style="font-family: 'Outfit', sans-serif; font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 20px !important;">To prevent metered paywall bypasses, reading articles in Incognito or Private Browsing mode is not supported. Please sign in or browse in standard mode to continue.</p>
									<a href="${presspaywall_vars.login_url}" class="ap-promo-modal-cta-btn" style="width: 100%; display: block; text-align: center; border: none; font-size: 15px; font-weight: 600; padding: 12px; border-radius: 8px; cursor: pointer; color: #ffffff; background: var(--ap-accent-color, #2563eb); text-decoration: none; box-sizing: border-box; margin-bottom: 15px;">Sign In to Your Account</a>
									<a href="${presspaywall_vars.signup_url}" style="color: #475569; font-weight: 600; text-decoration: none; font-size: 13px;">Register for Free Account</a>
								</div>
							</div>
						</div>
					`);
					
					// Apply style overrides to block scroll
					$('body').css({
						'overflow': 'hidden',
						'height': '100vh'
					});
					
					$('body').append(incognitoOverlay);
				}
			});
		}
	});
})(jQuery);

jQuery(document).ready(function($) {

	// 1. Tabbed Signup Switcher & Field Controls
	$('.signup-tab-btn').on('click', function() {
		var tab = $(this).data('tab');
		
		$('.signup-tab-btn').removeClass('active');
		$(this).addClass('active');
		
		$('.ap-signup-tab-panel').removeClass('active');
		$('#ap-signup-tab-' + tab).addClass('active');
		
		$('#ap_account_type').val(tab);
		
		// Adjust field required attributes based on tab
		if (tab === 'corporate') {
			$('#ap_company, #ap_job_title, #ap_b2b_domains').prop('required', true);
			// Trigger calculator update
			updateB2BCalculator();
		} else {
			$('#ap_company, #ap_job_title, #ap_b2b_domains').prop('required', false);
		}
	});

	// B2C individual radio cards styling highlight
	$(document).on('click', '.b2c-package-selector .presspaywall-radio-card', function() {
		$('.b2c-package-selector .presspaywall-radio-card').removeClass('active');
		$(this).addClass('active');
		$(this).find('input[type="radio"]').prop('checked', true);
	});

	// Keep the highlight in step when the plan is chosen with the keyboard (arrow keys on the radios)
	$(document).on('change', '.b2c-package-selector input[type="radio"]', function() {
		var $group = $(this).closest('.b2c-package-selector');
		$group.find('.presspaywall-radio-card').removeClass('active');
		$(this).closest('.presspaywall-radio-card').addClass('active');
	});

	// B2B Dynamic Pricing Calculator Function
	function updateB2BCalculator() {
		var $config = $('#b2b-calc-config');
		if ($config.length === 0) return;

		var currency = $('#ap_currency_select').val() || 'USD';
		var isNgn = currency === 'NGN';
		
		var pricePerSeat = isNgn ? parseFloat($config.data('price-ngn')) : parseFloat($config.data('price-usd'));
		var threshold = parseInt($config.data('threshold')) || 10;
		var discLow = parseFloat($config.data('disc-low')) || 0;
		var discHigh = parseFloat($config.data('disc-high')) || 0;
		
		var seats = parseInt($('#ap_b2b_seats').val()) || 1;
		if (seats < 1) seats = 1;

		var subtotal = pricePerSeat * seats;
		var discountPercent = seats >= threshold ? discHigh : discLow;
		var discountAmount = subtotal * (discountPercent / 100);
		var total = subtotal - discountAmount;
		
		var symbol = isNgn ? '₦' : '$';

		// Update UI elements
		$('#calc-base-price').text(symbol + pricePerSeat.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
		$('#calc-seats').text(seats);
		$('#calc-subtotal').text(symbol + subtotal.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
		$('#calc-discount-percent').text(discountPercent);
		$('#calc-discount-percent').closest('.b2b-calc-row').toggle(discountPercent > 0);
		$('#calc-discount-val').text(symbol + discountAmount.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
		$('#calc-total').text(symbol + total.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
	}

	// Currency switcher handler
	$('#ap_currency_select').on('change', function() {
		var currency = $(this).val();
		var isNgn = currency === 'NGN';
		var symbol = isNgn ? '₦' : '$';

		// Update individual package displays & dropdown options
		$('.b2c-price-display').each(function() {
			var price = isNgn ? parseFloat($(this).data('price-ngn')) : parseFloat($(this).data('price-usd'));
			$(this).find('.currency-symbol').text(symbol);
			$(this).find('.price-val').text(price.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
		});

		$('select.b2c-package-selector option').each(function() {
			var price = isNgn ? parseFloat($(this).data('price-ngn')) : parseFloat($(this).data('price-usd'));
			var label = $(this).data('label');
			$(this).text(label + ' - ' + symbol + price.toLocaleString(undefined, {minimumFractionDigits: isNgn ? 0 : 2, maximumFractionDigits: isNgn ? 0 : 2}));
		});

		// Update B2B calculator
		updateB2BCalculator();
	});

	// Seats count change input handler
	$('#ap_b2b_seats').on('input keyup change', function() {
		updateB2BCalculator();
	});

	// Trigger default check on startup (default currency based on browser time zone).
	// When the server has locked the currency (geo-pricing), keep its choice.
	if ($('#ap_currency_select').length > 0 && $('#ap_currency_select').data('locked')) {
		$('#ap_currency_select').trigger('change');
	} else if ($('#ap_currency_select').length > 0) {
		var tz = '';
		try {
			tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
		} catch(e) {}
		
		var isNigeria = tz === 'Africa/Lagos' || navigator.language.includes('NG') || navigator.language.includes('ng');
		if (isNigeria) {
			$('#ap_currency_select').val('NGN').trigger('change');
		} else {
			$('#ap_currency_select').val('USD').trigger('change');
		}
	}

	// 2. Client-side password mismatch verification
	$('#presspaywall-signup-form').on('submit', function(e) {
		var password = $('#ap_password').val();
		if (password && password.length < 8) {
			alert('Security Policy: Your password must be at least 8 characters long.');
			e.preventDefault();
			return false;
		}
	});

	// Password validation inside Reset form
	$('form[action=""]').on('submit', function(e) {
		var passAction = $(this).find('input[name="ap_action"]').val();
		
		if (passAction === 'reset_password' || passAction === 'change_password') {
			var newPass = $(this).find('#ap_new_pass, #ap_new_password').val();
			var confPass = $(this).find('#ap_confirm_pass, #ap_confirm_new_password').val();

			if (newPass !== confPass) {
				alert('Validation Error: The new password fields do not match.');
				e.preventDefault();
				return false;
			}

			if (newPass && newPass.length < 8) {
				alert('Security Policy: The new password must be at least 8 characters long.');
				e.preventDefault();
				return false;
			}
		}
	});

	// Close alert notifications smoothly
	$(document).on('click', '.presspaywall-alert', function() {
		$(this).fadeOut(300);
	});

	// Paywall gate (register / profile / subscribe): close with the X or Esc, reopen from the teaser.
	// Closing only hides it. The server never sent the full article, and the gate renders again
	// on the next blocked article, so nothing about the dismissal is stored.
	function closePaywallGate($gate) {
		$gate.removeClass('show');
		var $reopen = $gate.nextAll('.presspaywall-gate-reopen').first();
		$reopen.prop('hidden', false);
		$reopen.find('.presspaywall-gate-reopen-btn').trigger('focus');
	}

	function openPaywallGate($gate) {
		$gate.nextAll('.presspaywall-gate-reopen').first().prop('hidden', true);
		$gate.addClass('show');
		// Wait a frame: the backdrop is still visibility:hidden as the class flips, and hidden elements can't take focus.
		setTimeout(function() {
			$gate.find('input:not([type="hidden"]), a[href], button').not('.presspaywall-gate-close').first().trigger('focus');
		}, 50);
	}

	$(document).on('click', '.presspaywall-gate-close', function() {
		closePaywallGate($(this).closest('.presspaywall-gate'));
	});

	$(document).on('click', '.presspaywall-gate-reopen-btn', function() {
		openPaywallGate($(this).closest('.presspaywall-gate-reopen').prevAll('.presspaywall-gate').first());
	});

	$(document).on('keydown', function(e) {
		if (e.key !== 'Escape' && e.key !== 'Esc') {
			return;
		}
		var $gate = $('.presspaywall-gate.show').last();
		if ($gate.length) {
			closePaywallGate($gate);
		}
	});

	// 3. Promotional Modal Popup Logic
	var $promoModal = $('#ap-promo-modal');
	if ($promoModal.length > 0) {
		// Check if dismissed in the last 24 hours
		var lastDismissed = localStorage.getItem('presspaywall_promo_dismissed_time');
		var isDismissed = false;
		
		if (lastDismissed) {
			// Dismiss valid for 24 hours (86,400,000 milliseconds)
			if (Date.now() - parseInt(lastDismissed) < 86400000) {
				isDismissed = true;
			}
		}

		if (!isDismissed) {
			// Show modal after 1.5 seconds delay for premium experience
			setTimeout(function() {
				$promoModal.addClass('show');
				
				// Track impression!
				var segment = $promoModal.attr('data-segment') || 'guest';
				$.ajax({
					url: presspaywall_vars.ajax_url,
					type: 'POST',
					data: {
						action: 'presspaywall_track_promo',
						track_action: 'impression',
						segment: segment,
						nonce: presspaywall_vars.nonce
					}
				});
			}, 1500);
		}

		// Close Modal handlers
		function closePromoModal() {
			$promoModal.removeClass('show');
			localStorage.setItem('presspaywall_promo_dismissed_time', Date.now());
		}

		$promoModal.find('.ap-promo-modal-close').on('click', function() {
			closePromoModal();
		});

		// Close modal if user clicks outside the box
		$promoModal.on('click', function(e) {
			if ($(e.target).hasClass('ap-promo-modal-backdrop')) {
				closePromoModal();
			}
		});

		// Track and handle CTA click
		$promoModal.find('.ap-promo-modal-cta-btn').on('click', function(e) {
			var ctaUrl = $(this).attr('href');
			var segment = $promoModal.attr('data-segment') || 'guest';

			if (ctaUrl && ctaUrl !== '#' && !ctaUrl.startsWith('javascript:')) {
				e.preventDefault(); // Prevent immediate redirect to let tracking ajax run

				localStorage.setItem('presspaywall_promo_dismissed_time', Date.now());
				$promoModal.removeClass('show');

				$.ajax({
					url: presspaywall_vars.ajax_url,
					type: 'POST',
					data: {
						action: 'presspaywall_track_promo',
						track_action: 'click',
						segment: segment,
						nonce: presspaywall_vars.nonce
					},
					complete: function() {
						window.location.href = ctaUrl;
					}
				});

				// Safety timeout redirect if AJAX request hangs
				setTimeout(function() {
					window.location.href = ctaUrl;
				}, 400);
			} else {
				// Fallback if there is no redirect
				localStorage.setItem('presspaywall_promo_dismissed_time', Date.now());
				$promoModal.removeClass('show');

				$.ajax({
					url: presspaywall_vars.ajax_url,
					type: 'POST',
					data: {
						action: 'presspaywall_track_promo',
						track_action: 'click',
						segment: segment,
						nonce: presspaywall_vars.nonce
					}
				});
			}
		});
	}

	// Coupon validation helper
	function validateAndApplyCoupon(couponCode, isTierChange) {
		var selectedTier = $('#ap_selected_tier').val() || 'monthly';
		var $messageDiv = $('#ap_coupon_message');
		var currency = $('#ap_pricing_currency_select').length > 0 ? $('#ap_pricing_currency_select').val() : ($('#ap_currency_select').length > 0 ? $('#ap_currency_select').val() : 'USD');
		var symbol = currency === 'NGN' ? '₦' : '$';
		
		if (!couponCode) {
			$messageDiv.hide().text('');
			var originalPrice = $('.ap-tier-pill.active').data('price') || '9.99';
			$('#ap_selected_price').val(originalPrice);
			$('.ap-form-coupon-code').val('');
			
			$('#b2c-price-amount').text(presspaywallFormatPrice(symbol, originalPrice));
			return;
		}

		$.ajax({
			url: presspaywall_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'presspaywall_validate_coupon',
				coupon: couponCode,
				tier: selectedTier,
				currency: currency,
				nonce: presspaywall_vars.nonce
			},
			success: function(response) {
				if (response.success) {
					$messageDiv.css('color', '#16a34a').text(response.data.message).show();
					
					var discountedPrice = response.data.discounted_price;
					$('#ap_selected_price').val(discountedPrice);
					$('.ap-form-coupon-code').val(couponCode);
					
					$('#b2c-price-amount').text(presspaywallFormatPrice(symbol, discountedPrice));
				} else {
					if (!isTierChange) {
						$messageDiv.css('color', '#dc2626').text(response.data.message).show();
					} else {
						$messageDiv.hide().text('');
					}
					
					var originalPrice = $('.ap-tier-pill.active').data('price') || '9.99';
					$('#ap_selected_price').val(originalPrice);
					$('.ap-form-coupon-code').val('');
					
					$('#b2c-price-amount').text(presspaywallFormatPrice(symbol, originalPrice));
				}
			},
			error: function() {
				if (!isTierChange) {
					$messageDiv.css('color', '#dc2626').text('Error validating coupon.').show();
				}
			}
		});
	}

	// 4. Dynamic Billing Tier Selector pills
	$('.ap-tier-pill').on('click', function() {
		var $btn = $(this);
		var tier = $btn.data('tier');
		var price = $btn.data('price');
		var label = $btn.data('desc');

		// Toggle active class on pills
		$('.ap-tier-pill').removeClass('active');
		$btn.addClass('active');

		// Update hidden inputs
		$('#ap_selected_tier').val(tier);
		$('#ap_selected_price').val(price);

		// Update hidden input in Stripe checkout form if present
		$('.ap-form-selected-tier').val(tier);

		// Update cycle label
		$('#b2c-price-cycle').fadeOut(100, function() {
			$(this).text(label).fadeIn(100);
		});

		var couponCode = $('#ap_coupon_code_input').val();
		validateAndApplyCoupon(couponCode ? couponCode.trim() : '', true);
	});

	// Apply coupon button click
	$(document).on('click', '#ap_apply_coupon_btn', function(e) {
		e.preventDefault();
		var couponCode = $('#ap_coupon_code_input').val();
		validateAndApplyCoupon(couponCode ? couponCode.trim() : '', false);
	});

	// Trigger apply on pressing Enter key inside coupon input field
	$(document).on('keypress', '#ap_coupon_code_input', function(e) {
		if (e.which === 13) {
			e.preventDefault();
			var couponCode = $(this).val();
			validateAndApplyCoupon(couponCode ? couponCode.trim() : '', false);
		}
	});

	// Initialize coupon validation on load if there's a default code present
	if ($('#ap_coupon_code_input').length > 0) {
		var initialCoupon = $('#ap_coupon_code_input').val();
		if (initialCoupon) {
			validateAndApplyCoupon(initialCoupon.trim(), true);
		}
	}

	// 5. Account/Profile Tabs Toggle
	var $profileTabs = $('.ap-profile-tabs li');
	var $profilePanels = $('.ap-profile-tab-panel');
	if ($profileTabs.length > 0) {
		function activateTab(tabId) {
			$profileTabs.removeClass('active');
			$profilePanels.removeClass('active');

			$('.ap-profile-tabs li[data-tab="' + tabId + '"]').addClass('active');
			$('#ap-tab-' + tabId).addClass('active');
			
			// Store tab in localStorage
			localStorage.setItem('ap_active_profile_tab', tabId);
		}

		$profileTabs.on('click', function() {
			var tabId = $(this).data('tab');
			activateTab(tabId);
			// Also update URL hash to stay on page refresh/redirects
			window.location.hash = tabId;
		});

		// Check URL hash first, then local storage, default to overview
		var initialTab = window.location.hash.replace('#', '');
		if (!initialTab) {
			initialTab = localStorage.getItem('ap_active_profile_tab');
		}
		
		var validTabs = ['overview', 'personal', 'notifications', 'security', 'subscribe', 'history', 'upgrade-account'];
		if (initialTab && validTabs.indexOf(initialTab) !== -1) {
			activateTab(initialTab);
		} else {
			activateTab('overview');
		}

		// Also handle direct hash changes
		$(window).on('hashchange', function() {
			var hash = window.location.hash.replace('#', '');
			if (hash && validTabs.indexOf(hash) !== -1) {
				activateTab(hash);
			}
		});
	}

	// 6. Password Visibility Toggle
	$(document).on('click', '.ap-password-toggle-btn', function(e) {
		e.preventDefault();
		var $btn = $(this);
		var $wrapper = $btn.closest('.ap-password-input-wrapper');
		var $input = $wrapper.find('input');

		if ($input.attr('type') === 'password') {
			$input.attr('type', 'text');
			$btn.find('.ap-eye-open').hide();
			$btn.find('.ap-eye-closed').show();
		} else {
			$input.attr('type', 'password');
			$btn.find('.ap-eye-open').show();
			$btn.find('.ap-eye-closed').hide();
		}
	});

	// Each currency is paid through one gateway (Settings > Payment Gateways); hide the rest.
	function presspaywallShowGatewaysFor(currency) {
		if (typeof presspaywall_vars === 'undefined') return;
		var map = presspaywall_vars.currency_gateways || {};
		var assigned = map[currency] || '';
		$('[data-ap-gateway]').each(function() {
			var gw = $(this).attr('data-ap-gateway');
			var supported = presspaywall_vars.gateway_currencies && presspaywall_vars.gateway_currencies[gw];
			var allowed = (!supported || supported.indexOf(currency) !== -1) && (!assigned || assigned === gw);
			$(this).toggle(allowed);
		});
	}

	// 7. Subscribe Currency Selector Switcher inside My Account
	$(document).on('change', '#ap_pricing_currency_select', function() {
		var currency = $(this).val();
		var isNgn = currency === 'NGN';
		var symbol = isNgn ? '₦' : '$';

		// Update each ap-tier-pill's data-price based on selected currency
		$('.ap-tier-pill').each(function() {
			var priceUsd = $(this).attr('data-price-usd');
			var priceNgn = $(this).attr('data-price-ngn');
			var price = isNgn ? priceNgn : priceUsd;
			$(this).attr('data-price', price).data('price', price);
		});

		// Trigger click on active pill to update hidden inputs and display
		var $activePill = $('.ap-tier-pill.active');
		if ($activePill.length > 0) {
			$activePill.trigger('click');
		}

		// Update hidden currency inputs
		$('.ap-form-selected-currency').val(currency);

		// Show only the gateway that takes this currency.
		presspaywallShowGatewaysFor(currency);

		// Ensure the symbol on b2c-price-amount is correct
		var priceVal = parseFloat($('#ap_selected_price').val() || '9.99');
		$('#b2c-price-amount').text(presspaywallFormatPrice(symbol, priceVal));
	});

	// Initialize Pricing currency select dropdown
	if ($('#ap_pricing_currency_select').length > 0) {
		var saved = $('#ap_pricing_currency_select').data('saved');
		if ($('#ap_pricing_currency_select').data('locked')) {
			// Geo-pricing: the server chose the visitor's currency.
			$('#ap_pricing_currency_select').trigger('change');
		} else if (!saved) {
			var tz = '';
			try {
				tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
			} catch(e) {}
			var isNigeria = tz === 'Africa/Lagos' || navigator.language.includes('NG') || navigator.language.includes('ng');
			if (isNigeria) {
				$('#ap_pricing_currency_select').val('NGN').trigger('change');
			} else {
				$('#ap_pricing_currency_select').val('USD').trigger('change');
			}
		} else {
			$('#ap_pricing_currency_select').trigger('change');
		}
	}

	// 8. High-Traffic Cache-Safe Paywall: the cached page only holds a teaser.
	// The server meters the view and returns the full article only if this reader is allowed to see it.
	$('.presspaywall-high-traffic-container').each(function() {
		var $container = $(this);
		var postId = $container.data('post-id');

		if (!postId) return;

		$.ajax({
				url: presspaywall_vars.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'presspaywall_check_high_traffic_access',
					post_id: postId,
					nonce: presspaywall_vars.nonce
				},
				success: function(response) {
					if (response.success && response.data) {
						if (response.data.allowed) {
							$container.html(response.data.content || '');

							// Subscribers and free posts are not metered: no "articles remaining" reminder
							if (response.data.unmetered) return;

							// Show slide-in "free articles left" reminder (message built server-side from the real limit)
							if (response.data.slidein_message) {
								setTimeout(function() {
									$('#presspaywall-slidein-message').html(response.data.slidein_message);
									$('#presspaywall-slidein-notification').addClass('show');
								}, 1500);
							}
						} else {
							$container.find('.presspaywall-lock-placeholder').html(response.data.paywall_html);
						}
					}
				},
				error: function(xhr, status, error) {
					console.error("PressPaywall: AJAX check failed", error);
				}
			});
	});
});
