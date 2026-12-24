/**
 * All Addons page helpers.
 *
 * 1. Keep the "All" counter correct when Pro addon cards (which have no
 *    toggle) are listed next to the free addons. The core counter only
 *    counts toggle checkboxes.
 * 2. When opened from an "Enable in UACF7 Addons" button
 *    (?uacf7_focus=<addon option id>), scroll to that addon card and
 *    highlight it so the user can switch it on right away.
 */
(function ($) {
	'use strict';

	function uacf7ProUpsellFixAllCount() {
		var total = $('.uacf7-addon-setting-content .uacf7-single-addon-setting').length;
		$('.uacf7-addon-filter-button.all .uacf7-addon-filter-cta-count').text(total);
	}

	function uacf7ProUpsellFocusAddon() {
		var params = new URLSearchParams(window.location.search);
		var id = params.get('uacf7_focus');

		if (!id || !/^[a-z0-9_]+$/i.test(id)) {
			return;
		}

		var $card = $('.uacf7-addon-setting-content .uacf7-fields-' + id).first();
		if (!$card.length) {
			return;
		}

		// Make sure the card is visible (reset any active filter to "All").
		$('.uacf7-addon-filter-button.all').trigger('click');

		$card.addClass('uacf7-addon-focus');
		$('html, body').animate({ scrollTop: $card.offset().top - 120 }, 400);

		setTimeout(function () {
			$card.removeClass('uacf7-addon-focus');
		}, 6000);
	}

	$(function () {
		// The core counter runs in a nested ready handler, so run after it.
		setTimeout(function () {
			uacf7ProUpsellFixAllCount();
			uacf7ProUpsellFocusAddon();
		}, 0);
		$(window).on('load', uacf7ProUpsellFixAllCount);

		// The core script recounts after every toggle change; run after it.
		$(document).on('change', '.uacf7-addon-input-field', function () {
			setTimeout(uacf7ProUpsellFixAllCount, 0);
		});
	});
})(jQuery);
