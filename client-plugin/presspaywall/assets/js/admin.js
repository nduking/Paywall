/**
 * PressPaywall Admin Panel Scripts
 * Clean, lightweight UI animations and simple client-side checks.
 */

jQuery(document).ready(function($) {

	// 1. Settings Segment Thresholds Validation
	$('#segment_casual, #segment_engaged').on('change', function() {
		var casualVal = parseInt($('#segment_casual').val());
		var engagedVal = parseInt($('#segment_engaged').val());

		if (casualVal >= engagedVal) {
			alert('Paywall Admin Notice: Casual reader threshold should be lower than Engaged reader threshold.');
			$('#segment_casual').val(Math.max(1, engagedVal - 2));
		}
	});

	// 2. Simple hover interactions on custom SVG chart nodes
	$('circle').hover(
		function() {
			$(this).attr('r', '6');
			$(this).css('cursor', 'pointer');
		},
		function() {
			$(this).attr('r', '4');
		}
	);

	// 3. Tab switcher for settings page
	function showSettingsTab(targetTab) {
		var $btn = $('.settings-tabs-nav .tab-btn[data-tab="' + targetTab + '"]');
		if (!$btn.length || !$('#tab-' + targetTab).length) {
			return false;
		}
		$('.settings-tabs-nav .tab-btn').removeClass('active');
		$btn.addClass('active');

		$('.tab-content').removeClass('active');
		$('#tab-' + targetTab).addClass('active');
		return true;
	}

	$('.settings-tabs-nav .tab-btn').on('click', function() {
		var targetTab = $(this).data('tab');
		if (showSettingsTab(targetTab)) {
			// Remember it so saving (a full page reload) comes back to the same tab.
			try { sessionStorage.setItem('presspaywall_settings_tab', targetTab); } catch (e) {}
		}
	});

	if ($('.settings-tabs-nav').length) {
		var savedTab = null;
		try { savedTab = sessionStorage.getItem('presspaywall_settings_tab'); } catch (e) {}
		if (savedTab) {
			showSettingsTab(savedTab);
		}
	}

	// 4. WordPress Media Library Uploader for Promo Banner (Generalized)
	$(document).on('click', '[id^="presspaywall_upload_banner_btn"]', function(e) {
		e.preventDefault();
		var $btn = $(this);
		var suffix = $btn.attr('id').replace('presspaywall_upload_banner_btn', '');
		
		var file_frame = wp.media.frames.file_frame = wp.media({
			title: 'Select Promo Banner Image',
			button: {
				text: 'Use Image'
			},
			multiple: false
		});

		file_frame.on('select', function() {
			var attachment = file_frame.state().get('selection').first().toJSON();
			$('#promo_banner_url' + suffix).val(attachment.url);
			$('#promo_banner_preview' + suffix).attr('src', attachment.url);
			$('#promo_banner_preview_container' + suffix).show();
		});

		file_frame.open();
	});

	// Also update preview when manual URL is pasted or typed
	$(document).on('input change', '[id^="promo_banner_url"]', function() {
		var $input = $(this);
		var suffix = $input.attr('id').replace('promo_banner_url', '');
		var url = $input.val();
		if (url) {
			$('#promo_banner_preview' + suffix).attr('src', url);
			$('#promo_banner_preview_container' + suffix).show();
		} else {
			$('#promo_banner_preview_container' + suffix).hide();
		}
	});

	// 5. Dynamic Custom Subscription Plan Tiers Adder
	var customPlanIndex = $('.custom-tier-card').length;
	$('#ap-add-custom-plan-btn').on('click', function() {
		var card = `
		<div class="ap-tier-editor-card custom-tier-card" style="border: 1px solid #10b981; padding: 12px; border-radius: 8px; background: #ecfdf5; position: relative;">
			<button type="button" class="ap-delete-custom-plan" style="position: absolute; right: 8px; top: 8px; background: none; border: none; color: #ef4444; font-weight: bold; cursor: pointer; font-size: 14px; padding: 0;">&times;</button>
			<div style="margin-bottom: 8px; padding-right: 15px;">
				<input name="presspaywall_settings[custom_plans][${customPlanIndex}][name]" type="text" placeholder="Plan Name (e.g. Weekly)" style="width: 100%; font-size:12px; font-weight:600; padding: 4px;" required>
			</div>
			<div style="display: flex; flex-direction: column; gap: 6px;">
				<div style="display: flex; align-items: center; gap: 6px;">
					<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">Days:</span>
					<input name="presspaywall_settings[custom_plans][${customPlanIndex}][days]" type="number" min="1" placeholder="7" style="width: 80px; padding: 4px; font-size:12px;" required>
				</div>
				<div style="display: flex; align-items: center; gap: 6px;">
					<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">USD:</span>
					<input name="presspaywall_settings[custom_plans][${customPlanIndex}][price_usd]" type="number" step="0.01" placeholder="2.99" style="width: 80px; padding: 4px; font-size:12px;" required>
				</div>
				<div style="display: flex; align-items: center; gap: 6px;">
					<span style="font-weight: 500; font-size:12px; color:#475569; width: 40px;">NGN:</span>
					<input name="presspaywall_settings[custom_plans][${customPlanIndex}][price_ngn]" type="number" step="1" placeholder="2500" style="width: 80px; padding: 4px; font-size:12px;" required>
				</div>
			</div>
		</div>`;
		$('.ap-tiers-editor-grid').append(card);
		customPlanIndex++;
	});

	$(document).on('click', '.ap-delete-custom-plan', function(e) {
		e.preventDefault();
		$(this).closest('.custom-tier-card').remove();
	});
});
