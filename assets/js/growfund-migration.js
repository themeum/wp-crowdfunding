/**
 * WP Crowdfunding → Growfund migration screen.
 *
 * Drives the batch loop: each request processes one batch on the server and
 * returns the progress; the next request continues from the stored cursor.
 * Closing the page simply pauses the loop; reopening it resumes.
 */
jQuery(function ($) {
	'use strict';

	var config = window.wpcfGrowfundMigration;
	var $root = $('#wpcf-gf-migration');

	if (!config || !$root.length) {
		return;
	}

	var i18n = config.i18n;
	var loops = { migration: false, removal: false };
	var BUSY_DELAY = 3000;
	var ERROR_DELAY = 5000;
	var MAX_ERRORS_IN_A_ROW = 5;

	function post(action, data) {
		return $.ajax({
			url: config.ajaxUrl,
			method: 'POST',
			dataType: 'json',
			data: $.extend({ action: action, nonce: config.migration_nonce }, data || {})
		});
	}

	function feedback(message, type) {
		var $box = $root.find('.wpcf-gf-feedback');
		if (!message) {
			$box.attr('hidden', true);
			return;
		}
		$box.removeClass('notice-error notice-success notice-info')
			.addClass('notice-' + (type || 'info'))
			.removeAttr('hidden')
			.find('p').text(message);
	}

	function statusLabel(status) {
		return i18n.status[status] || status;
	}

	function renderSteps($container, steps, doneWord) {
		$container.empty();
		$.each(steps || [], function (_, step) {
			var total = Math.max(step.total, step.processed);
			var percent = total > 0 ? Math.round((step.processed / total) * 100) : (step.done ? 100 : 0);
			var $row = $('<div class="wpcf-gf-step"/>').toggleClass('is-done', !!step.done);

			$('<div class="wpcf-gf-step-label"/>').text(step.label).appendTo($row);

			var $bar = $('<div class="wpcf-gf-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100"/>')
				.attr('aria-valuenow', percent)
				.attr('aria-label', step.label);
			$('<span/>').css('width', percent + '%').appendTo($bar);
			$bar.appendTo($row);

			var parts = [step.processed + ' ' + i18n.of + ' ' + step.total];
			parts.push(step.migrated + ' ' + doneWord);
			if (step.skipped) {
				parts.push(step.skipped + ' ' + i18n.skipped);
			}
			if (step.failed) {
				parts.push(step.failed + ' ' + i18n.failed);
			}
			$('<div class="wpcf-gf-step-meta"/>').text(parts.join(' · ')).appendTo($row);

			$row.appendTo($container);
		});
	}

	function renderErrors($box, errors) {
		var $list = $box.find('ul').empty();
		if (!errors || !errors.length) {
			$box.attr('hidden', true);
			return;
		}
		$.each(errors, function (_, error) {
			var text = (error.step ? '[' + error.step + (error.item ? ' #' + error.item : '') + '] ' : '') + error.message;
			$('<li/>').text(text).appendTo($list);
		});
		$box.removeAttr('hidden');
	}

	function renderChecks(checks) {
		var $list = $root.find('[data-role="checks"]').empty();
		$.each(checks || [], function (_, check) {
			var $li = $('<li class="wpcf-gf-check"/>').addClass('is-' + check.status);
			$('<strong/>').text(check.label + ': ').appendTo($li);
			$li.append(document.createTextNode(check.message));
			$li.appendTo($list);
		});
	}

	/* ---------- Busy state ---------- */

	// While any request or batch loop is in flight, every action button is
	// disabled. A button's own disabled state (e.g. Start when checks fail) is
	// kept separately so it is restored once the screen is idle again.
	var pending = 0;
	// The button whose request is in flight, and per job the button that
	// started the batch loop; both show a spinner.
	var requestButton = null;
	var loopButton = { migration: null, removal: null };
	// Loop started without a click (e.g. reopening the page mid-run).
	var loopFallback = { migration: 'resume', removal: 'removal-start' };

	function isBusy() {
		return pending > 0 || loops.migration || loops.removal;
	}

	function applyBusy() {
		var busy = isBusy();
		// Pause must stay usable while the migration loop runs, or it could never be paused.
		var pauseAllowed = loops.migration && pending === 0;
		var $buttons = $root.find('button[data-action]');

		$root.toggleClass('is-busy', busy).attr('aria-busy', busy ? 'true' : 'false');
		$buttons.each(function () {
			var $btn = $(this);
			var exempt = $btn.data('action') === 'pause' && pauseAllowed;
			$btn.prop('disabled', !!$btn.data('wpcfDisabled') || (busy && !exempt));
		});

		$buttons.removeClass('is-loading').removeAttr('aria-busy');
		$.each(loops, function (job, running) {
			if (running) {
				var $btn = $root.find('[data-action="' + (loopButton[job] || loopFallback[job]) + '"]');
				show($btn, true);
				$btn.addClass('is-loading').attr('aria-busy', 'true').prop('disabled', true);
			}
		});
		if (requestButton) {
			requestButton.addClass('is-loading').attr('aria-busy', 'true');
		}
	}

	function setDisabled($btn, flag) {
		$btn.data('wpcfDisabled', !!flag);
		applyBusy();
	}

	function setLoop(job, running) {
		loops[job] = running;
		if (!running) {
			loopButton[job] = null;
		}
		applyBusy();
	}

	// $btn (optional) is the clicked button that shows the spinner.
	function track(promise, $btn) {
		pending++;
		if ($btn && $btn.length) {
			requestButton = $btn;
		}
		applyBusy();
		promise.always(function () {
			pending--;
			if ($btn && requestButton === $btn) {
				requestButton = null;
			}
			applyBusy();
		});
		return promise;
	}

	function show($el, visible) {
		if (visible) {
			$el.removeAttr('hidden');
		} else {
			$el.attr('hidden', true);
		}
	}

	/* ---------- Migration ---------- */

	var lastMigrationState = null;

	function renderMigration(state) {
		if (!state) {
			return;
		}
		lastMigrationState = state;
		var status = state.status;
		var running = status === 'running';

		$root.find('[data-role="status"]').text(statusLabel(status));
		renderChecks(state.checks);
		renderSteps($root.find('[data-role="steps"]'), state.steps, i18n.migrated);
		renderErrors($root.find('[data-role="errors"]'), state.errors);

		// The mode is chosen once, when the migration is first started.
		$root.find('input[name="wpcf_gf_mode"]').prop('disabled', !!state.mode_locked || running || !state.can_start);
		show($root.find('[data-role="mode-locked"]'), !!state.mode_locked);
		show($root.find('[data-role="mode-warning"]'), !state.mode_locked);
		if (state.mode) {
			$root.find('input[name="wpcf_gf_mode"][value="' + state.mode + '"]').prop('checked', true);
		}

		// The server decides which buttons are shown and usable (state.actions):
		// Start only before the first run; Resume when there is something left to
		// migrate; Pause while running; Retry when there are failed records.
		var buttonStates = state.actions || {};
		$.each(['start', 'resume', 'pause', 'retry'], function (_, name) {
			var button = buttonStates[name] || {};
			var $btn = $root.find('[data-action="' + name + '"]');
			show($btn, !!button.visible);
			setDisabled($btn, !button.enabled);
		});
		applyBusy();

		var $verify = $root.find('[data-role="verification"]');
		var $tbody = $verify.find('tbody').empty();
		$.each(state.verification || [], function (_, row) {
			var $tr = $('<tr/>');
			$('<td/>').text(row.label).appendTo($tr);
			$('<td/>').text(row.source).appendTo($tr);
			$('<td/>').text(row.migrated).appendTo($tr);
			$('<td/>').text(row.skipped).appendTo($tr);
			$tr.appendTo($tbody);
		});
		show($verify, status === 'completed');

		if (running && !loops.migration) {
			runLoop('migration');
		}
	}

	/* ---------- Removal ---------- */

	function renderRemoval(state) {
		if (!state) {
			return;
		}
		var status = state.status;
		var running = status === 'running';
		var $section = $root.find('[data-role="removal"]');

		$section.find('[data-role="removal-status"]').text(statusLabel(status));
		renderSteps($section.find('[data-role="removal-steps"]'), status === 'idle' ? [] : state.steps, i18n.removed);
		renderErrors($section.find('[data-role="removal-errors"]'), state.errors);

		// One action only: "Remove original data". It is offered whenever there is
		// WP Crowdfunding data left (state.available) and no removal is running; a
		// new run also takes care of whatever an earlier, stopped run left behind.
		var canStart = state.available && !running;
		show($section.find('[data-role="removal-locked"]'), !state.available && !state.completed);
		show($section.find('[data-role="removal-form"]'), canStart);
		show($section.find('[data-action="removal-start"]'), canStart || running);
		show($section.find('[data-action="deactivate"]'), !!state.completed);
		updateRemovalButton();

		if (running && !loops.removal) {
			runLoop('removal');
		}
	}

	function updateRemovalButton() {
		var $section = $root.find('[data-role="removal"]');
		var ready = !$section.find('[data-role="removal-form"]').is('[hidden]')
			&& $section.find('[data-role="removal-ack"]').is(':checked')
			&& $.trim($section.find('[data-role="removal-confirm"]').val()) === config.confirmWord;
		setDisabled($section.find('[data-action="removal-start"]'), !ready);
	}

	/* ---------- Loop ---------- */

	var actions = {
		migration: { batch: 'wpcf_gf_migration_batch', render: renderMigration },
		removal: { batch: 'wpcf_gf_removal_batch', render: renderRemoval }
	};

	function runLoop(job) {
		var errorsInARow = 0;
		setLoop(job, true);

		function next() {
			post(actions[job].batch)
				.done(function (response) {
					errorsInARow = 0;
					var data = response && response.data ? response.data : {};
					if (!response.success) {
						setLoop(job, false);
						feedback(data.message || i18n.requestFailed, 'error');
						actions[job].render(data.state);
						return;
					}
					actions[job].render(data.state);
					if (data.busy) {
						feedback(i18n.retrying, 'info');
						setTimeout(next, BUSY_DELAY);
						return;
					}
					if (data.state && data.state.status === 'running') {
						setTimeout(next, 0);
						return;
					}
					setLoop(job, false);
					feedback('', '');
					refreshAll();
				})
				.fail(function () {
					// Timeouts and 5xx: the server keeps its cursor, so try again.
					errorsInARow++;
					if (errorsInARow >= MAX_ERRORS_IN_A_ROW) {
						setLoop(job, false);
						feedback(i18n.requestFailed, 'error');
						refreshAll();
						return;
					}
					setTimeout(next, ERROR_DELAY);
				});
		}

		next();
	}

	function refreshAll() {
		return track($.when(
			post('wpcf_gf_migration_status').done(function (r) {
				if (r && r.data) {
					renderMigration(r.data.state);
				}
			}),
			post('wpcf_gf_removal_status').done(function (r) {
				if (r && r.data) {
					renderRemoval(r.data.state);
				}
			})
		));
	}

	function simple(action, data, job, $btn) {
		feedback('', '');
		if ($btn && $btn.length) {
			// If this request starts the batch loop, keep the spinner on this button.
			loopButton[job] = $btn.data('action');
		}
		return track(post(action, data), $btn)
			.done(function (response) {
				var payload = response && response.data ? response.data : {};
				if (!response.success && payload.message) {
					feedback(payload.message, 'error');
				}
				actions[job].render(payload.state);
			})
			.fail(function () {
				feedback(i18n.requestFailed, 'error');
			});
	}

	// preconfirmed: the settings overwrite was already confirmed in the admin notice popup.
	function startMigration($btn, preconfirmed) {
		var mode = $root.find('input[name="wpcf_gf_mode"]:checked').val();
		if (!mode) {
			feedback(i18n.chooseMode, 'error');
			return;
		}
		if (!preconfirmed && !window.confirm(i18n.confirmStart)) {
			return;
		}
		var hidden = lastMigrationState && lastMigrationState.hidden_by_mode ? parseInt(lastMigrationState.hidden_by_mode[mode], 10) || 0 : 0;
		if (hidden > 0 && !window.confirm(i18n.confirmModeSwitch.replace('%d', hidden))) {
			return;
		}
		simple('wpcf_gf_migration_start', { mode: mode }, 'migration', $btn);
	}

	/* ---------- Events ---------- */

	$root.on('click', '[data-action="start"]', function (e) {
		e.preventDefault();
		startMigration($(this));
	});
	$root.on('click', '[data-action="resume"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_resume', {}, 'migration', $(this));
	});
	$root.on('click', '[data-action="pause"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_pause', {}, 'migration', $(this));
	});
	$root.on('click', '[data-action="retry"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_retry', {}, 'migration', $(this)).always(refreshAll);
	});

	$root.on('change keyup', '[data-role="removal-ack"], [data-role="removal-confirm"]', updateRemovalButton);
	$root.on('click', '[data-action="removal-start"]', function (e) {
		e.preventDefault();
		if (!window.confirm(i18n.confirmRemoval)) {
			return;
		}
		simple('wpcf_gf_removal_start', { confirm: $.trim($root.find('[data-role="removal-confirm"]').val()) }, 'removal', $(this));
	});
	$root.on('click', '[data-action="deactivate"]', function (e) {
		e.preventDefault();
		if (!window.confirm(i18n.confirmDeactivate)) {
			return;
		}
		track(post('wpcf_gf_deactivate_crowdfunding'), $(this)).done(function (response) {
			if (response && response.success && response.data.redirect) {
				window.location.href = response.data.redirect;
			} else if (response && response.data && response.data.message) {
				feedback(response.data.message, 'error');
			}
		});
	});

	// Keep Enter in the confirmation field from submitting the settings form.
	$root.on('keydown', 'input', function (e) {
		if (e.key === 'Enter') {
			e.preventDefault();
		}
	});

	// config.autostart is the mode chosen in the admin notice popup (queued server side, used once).
	refreshAll().always(function () {
		var $start = $root.find('[data-action="start"]');
		var $mode = config.autostart ? $root.find('input[name="wpcf_gf_mode"][value="' + config.autostart + '"]') : $();
		if (!$mode.length || !$start.is(':visible') || $start.prop('disabled')) {
			return;
		}
		$mode.prop('checked', true);
		$('html, body').animate({ scrollTop: $root.offset().top - 40 }, 200);
		startMigration($start, true);
	});
});
