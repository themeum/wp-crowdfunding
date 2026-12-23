/**
 * WP Crowdfunding → Growfund migration.
 *
 * Two parts, each active only when its markup is on the page:
 *  - #wpcf-gf-migration: progress view of the admin notice modal (migration);
 *  - #wpcf-gf-removal: Crowdfunding → Settings → Erase Data (sync of data
 *    added after the migration, then removal of the original data).
 *
 * Drives the batch loop: each request processes one batch on the server and
 * returns the progress; the next request continues from the stored cursor.
 * Closing the page simply pauses the loop; reopening the modal resumes.
 */
jQuery(function ($) {
	'use strict';

	var config = window.wpcfGrowfundMigration;
	var $root = $('#wpcf-gf-migration');
	var $removalRoot = $('#wpcf-gf-removal');

	if (!config || (!$root.length && !$removalRoot.length)) {
		return;
	}

	var $syncRoot = $removalRoot.find('[data-role="sync"]');
	var $roots = $root.add($removalRoot);
	// "sync" drives the same server job as "migration" (it is the migration
	// continuing after completion), from the Erase Data tab.
	var scopes = { migration: $root, removal: $removalRoot, sync: $syncRoot };

	var i18n = config.i18n;
	var loops = { migration: false, removal: false, sync: false, rollback: false };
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

	// job: 'migration' or 'removal', i.e. which part shows the message.
	function feedback(job, message, type) {
		var $box = scopes[job].find('.wpcf-gf-feedback').first();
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
	var loopButton = { migration: null, removal: null, sync: null, rollback: null };
	// Loop started without a click (e.g. reopening the page mid-run).
	var loopFallback = { migration: 'resume', removal: 'removal-start', sync: 'sync-resume', rollback: 'rollback-start' };

	function isBusy() {
		return pending > 0 || loops.migration || loops.removal || loops.sync || loops.rollback;
	}

	function applyBusy() {
		var busy = isBusy();
		// Pause must stay usable while the migration loop runs, or it could never be paused.
		var pauseAllowed = (loops.migration || loops.sync) && pending === 0;
		var $buttons = $roots.find('button[data-action]');

		$roots.toggleClass('is-busy', busy).attr('aria-busy', busy ? 'true' : 'false');
		$buttons.each(function () {
			var $btn = $(this);
			var action = $btn.data('action');
			var exempt = (action === 'pause' || action === 'sync-pause') && pauseAllowed;
			$btn.prop('disabled', !!$btn.data('wpcfDisabled') || (busy && !exempt));
		});

		$buttons.removeClass('is-loading').removeAttr('aria-busy');
		$.each(loops, function (job, running) {
			if (running) {
				var $btn = scopes[job].find('[data-action="' + (loopButton[job] || loopFallback[job]) + '"]');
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
		if (!state || !$root.length) {
			return;
		}
		lastMigrationState = state;
		var status = state.status;
		var running = status === 'running';

		$root.find('[data-role="status"]').text(statusLabel(status));
		renderChecks(state.checks);
		renderSteps($root.find('[data-role="steps"]'), state.steps, i18n.migrated);
		renderErrors($root.find('[data-role="errors"]'), state.errors);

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
		show($root.find('[data-role="completed-next"]'), status === 'completed');
		// Read by migrate-to-growfund.js to decide what closing the modal does.
		$root.attr('data-completed', status === 'completed' ? '1' : '0');
		$root.attr('data-status', status);
		// The modal cannot be closed while the migration runs; pause it first.
		$root.find('[data-modal-close]').prop('disabled', running);

		if (running && !loops.migration) {
			runLoop('migration');
		}
	}

	/* ---------- Sync (after the migration completed) ---------- */

	function renderSync(state) {
		if (!state || !$syncRoot.length) {
			return;
		}
		var status = state.status;
		var running = status === 'running';
		var syncing = !!state.syncing;

		$syncRoot.find('[data-role="sync-status"]').text(statusLabel(status));
		var pendingText = '';
		if (!syncing) {
			pendingText = state.pending_sync > 0 ? i18n.pendingSync.replace('%d', state.pending_sync) : i18n.upToDate;
		}
		$syncRoot.find('[data-role="sync-pending"]').text(pendingText);
		renderSteps($syncRoot.find('[data-role="sync-steps"]'), syncing ? state.steps : [], i18n.synced);
		renderErrors($syncRoot.find('[data-role="sync-errors"]'), syncing ? state.errors : []);

		var buttonStates = state.actions || {};
		$.each({ sync: 'sync', resume: 'sync-resume', pause: 'sync-pause', retry: 'sync-retry' }, function (name, action) {
			var button = buttonStates[name] || {};
			var $btn = $syncRoot.find('[data-action="' + action + '"]');
			show($btn, !!button.visible);
			setDisabled($btn, !button.enabled);
		});
		applyBusy();

		if (running && !loops.sync) {
			runLoop('sync');
		}
	}

	/* ---------- Removal ---------- */

	function renderRemoval(state) {
		if (!state || !$removalRoot.length) {
			return;
		}
		var status = state.status;
		var running = status === 'running';
		var $section = $removalRoot.find('[data-role="removal"]');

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

		// Once the data is removed, only "Deactivate WP Crowdfunding" is left.
		var removed = !!state.completed;
		show($syncRoot, !removed);
		show($section, !removed);
		// Rollback is no longer possible once the originals are gone.
		// Only hide here: renderRollback owns showing the card.
		if (removed) {
			show($removalRoot.find('[data-role="rollback"], [data-role="check"]'), false);
		}
		show($removalRoot.find('[data-role="removal-done"]'), removed);
		updateRemovalButton();

		if (running && !loops.removal) {
			runLoop('removal');
		}
	}

	function updateRemovalButton() {
		var $section = $removalRoot.find('[data-role="removal"]');
		var ready = !$section.find('[data-role="removal-form"]').is('[hidden]')
			&& $section.find('[data-role="removal-ack"]').is(':checked')
			&& $.trim($section.find('[data-role="removal-confirm"]').val()) === config.confirmWord;
		setDisabled($section.find('[data-action="removal-start"]'), !ready);
	}

	/* ---------- Loop ---------- */

	var actions = {
		migration: { batch: 'wpcf_gf_migration_batch', render: renderMigration },
		removal: { batch: 'wpcf_gf_removal_batch', render: renderRemoval },
		sync: { batch: 'wpcf_gf_migration_batch', render: renderSync }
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
						feedback(job, data.message || i18n.requestFailed, 'error');
						actions[job].render(data.state);
						return;
					}
					actions[job].render(data.state);
					if (data.busy) {
						feedback(job, i18n.retrying, 'info');
						setTimeout(next, BUSY_DELAY);
						return;
					}
					if (data.state && data.state.status === 'running') {
						setTimeout(next, 0);
						return;
					}
					setLoop(job, false);
					feedback(job, '', '');
					refreshAll();
				})
				.fail(function () {
					// Timeouts and 5xx: the server keeps its cursor, so try again.
					errorsInARow++;
					if (errorsInARow >= MAX_ERRORS_IN_A_ROW) {
						setLoop(job, false);
						feedback(job, i18n.requestFailed, 'error');
						refreshAll();
						return;
					}
					setTimeout(next, ERROR_DELAY);
				});
		}

		next();
	}

	function refreshMigration() {
		if (!$root.length) {
			return $.Deferred().resolve().promise();
		}
		if (!lastMigrationState) {
			$root.find('[data-role="status"]').text(i18n.loading);
		}
		return track(post('wpcf_gf_migration_status').done(function (r) {
			if (r && r.data) {
				renderMigration(r.data.state);
			}
		}));
	}

	function refreshRemoval() {
		if (!$removalRoot.length) {
			return $.Deferred().resolve().promise();
		}
		return track(post('wpcf_gf_removal_status').done(function (r) {
			if (r && r.data) {
				renderRemoval(r.data.state);
			}
		}));
	}

	function refreshSync() {
		if (!$syncRoot.length) {
			return $.Deferred().resolve().promise();
		}
		return track(post('wpcf_gf_migration_status').done(function (r) {
			if (r && r.data) {
				renderSync(r.data.state);
			}
		}));
	}

	function refreshAll() {
		return $.when(refreshMigration(), refreshSync(), refreshRemoval());
	}

	function simple(action, data, job, $btn) {
		feedback(job, '', '');
		if ($btn && $btn.length) {
			// If this request starts the batch loop, keep the spinner on this button.
			loopButton[job] = $btn.data('action');
		}
		return track(post(action, data), $btn)
			.done(function (response) {
				var payload = response && response.data ? response.data : {};
				if (!response.success && payload.message) {
					feedback(job, payload.message, 'error');
				}
				actions[job].render(payload.state);
			})
			.fail(function () {
				feedback(job, i18n.requestFailed, 'error');
			});
	}

	// The mode chosen in the modal; the settings overwrite was confirmed there.
	var chosenMode = '';

	function startMigration(mode, $btn) {
		var hidden = lastMigrationState && lastMigrationState.hidden_by_mode ? parseInt(lastMigrationState.hidden_by_mode[mode], 10) || 0 : 0;
		if (hidden > 0 && !window.confirm(i18n.confirmModeSwitch.replace('%d', hidden))) {
			return;
		}
		simple('wpcf_gf_migration_start', { mode: mode }, 'migration', $btn);
	}

	// "Start migration" in the modal: install/activate Growfund first. Growfund
	// boots on the next request, so the status and start requests follow.
	function setupAndStart(mode) {
		var $start = $root.find('[data-action="start"]');
		chosenMode = mode;
		feedback('migration', i18n.settingUp, 'info');
		$root.find('[data-role="status"]').text(i18n.loading);

		track(post('wpcf_gf_setup_growfund', { mode: mode }))
			.done(function (response) {
				if (!response || !response.success) {
					feedback('migration', response && response.data && response.data.message ? response.data.message : i18n.requestFailed, 'error');
					refreshMigration();
					return;
				}
				feedback('migration', '', '');
				refreshMigration().done(function () {
					// Only before the first run and when the checks pass.
					if ($start.is('[hidden]') || $start.data('wpcfDisabled')) {
						return;
					}
					startMigration(mode, $start);
				});
			})
			.fail(function () {
				feedback('migration', i18n.requestFailed, 'error');
				refreshMigration();
			});
	}

	/* ---------- Events ---------- */

	$(document).on('wpcf-gf-setup', function (e, mode) {
		setupAndStart(mode);
	});

	$(document).on('wpcf-gf-open', function () {
		if (!loops.migration && pending === 0) {
			refreshMigration();
		}
	});

	$root.on('click', '[data-action="start"]', function (e) {
		e.preventDefault();
		var mode = chosenMode || (lastMigrationState && lastMigrationState.mode) || '';
		if (!mode) {
			$(document).trigger('wpcf-gf-choose-mode');
			return;
		}
		startMigration(mode, $(this));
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

	$syncRoot.on('click', '[data-action="sync"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_sync', {}, 'sync', $(this)).always(refreshRemoval);
	});
	$syncRoot.on('click', '[data-action="sync-resume"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_resume', {}, 'sync', $(this));
	});
	$syncRoot.on('click', '[data-action="sync-pause"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_pause', {}, 'sync', $(this));
	});
	$syncRoot.on('click', '[data-action="sync-retry"]', function (e) {
		e.preventDefault();
		simple('wpcf_gf_migration_retry', {}, 'sync', $(this)).always(refreshAll);
	});

	$removalRoot.on('change keyup', '[data-role="removal-ack"], [data-role="removal-confirm"]', updateRemovalButton);
	$removalRoot.on('click', '[data-action="removal-start"]', function (e) {
		e.preventDefault();
		if (!window.confirm(i18n.confirmRemoval)) {
			return;
		}
		simple('wpcf_gf_removal_start', { confirm: $.trim($removalRoot.find('[data-role="removal-confirm"]').val()) }, 'removal', $(this));
	});
	$removalRoot.on('click', '[data-action="deactivate"]', function (e) {
		e.preventDefault();
		if (!window.confirm(i18n.confirmDeactivate)) {
			return;
		}
		track(post('wpcf_gf_deactivate_crowdfunding'), $(this)).done(function (response) {
			if (response && response.success && response.data.redirect) {
				window.location.href = response.data.redirect;
			} else if (response && response.data && response.data.message) {
				feedback('removal', response.data.message, 'error');
			}
		});
	});

	/* ---------- Going back ---------- */

	var $rollback = $removalRoot.find('[data-role="rollback"]');
	var $rollbackDone = $removalRoot.find('[data-role="rollback-done"]');
	scopes.rollback = $rollback;

	function renderRollback(state) {
		if (!state || !$rollback.length) {
			return;
		}
		var running = state.status === 'running';
		var finished = state.status === 'done';
		var blocked = !running && !finished && !state.available && !!state.blocker;

		show($rollback, !finished && !$removalRoot.find('[data-role="removal-done"]').is(':visible'));
		show($rollbackDone, finished);
		show($rollbackDone.find('[data-role="rollback-pro"]'), finished && !!state.pro);
		if (state.home) {
			$rollbackDone.find('[data-role="rollback-home"]').attr('href', state.home);
		}
		if (finished) {
			show($removalRoot.find('[data-role="check"], [data-role="removal"], [data-role="sync"], [data-role="removal-done"]'), false);
			return;
		}
		show($rollback.find('[data-role="rollback-blocked"]'), blocked);
		$rollback.find('[data-role="rollback-blocked"] p').text(state.blocker || '');
		renderSteps($rollback.find('[data-role="rollback-steps"]'), running ? state.steps : [], i18n.removed);
		show($rollback.find('[data-action="rollback-start"]'), state.available || running);

		if (running && !loops.rollback) {
			rollbackLoop();
		}
	}

	function rollbackLoop() {
		var errorsInARow = 0;
		setLoop('rollback', true);

		function stop() {
			setLoop('rollback', false);
		}

		function next() {
			post('wpcf_gf_rollback_batch')
				.done(function (response) {
					errorsInARow = 0;
					var data = response && response.data ? response.data : {};
					if (!response.success) {
						stop();
						feedback('removal', data.message || i18n.requestFailed, 'error');
						renderRollback(data.state);
						return;
					}
					renderRollback(data.state);
					if (data.busy) {
						setTimeout(next, BUSY_DELAY);
						return;
					}
					if (data.state && data.state.status === 'running') {
						setTimeout(next, 0);
						return;
					}
					stop();
					feedback('removal', '', '');
				})
				.fail(function () {
					errorsInARow++;
					if (errorsInARow >= MAX_ERRORS_IN_A_ROW) {
						stop();
						feedback('removal', i18n.requestFailed, 'error');
						return;
					}
					setTimeout(next, ERROR_DELAY);
				});
		}

		next();
	}

	function refreshRollback() {
		if (!$rollback.length) {
			return;
		}
		post('wpcf_gf_rollback_status').done(function (r) {
			if (r && r.success) {
				renderRollback(r.data.state);
			}
		});
	}

	$removalRoot.on('click', '[data-action="rollback-start"]', function (e) {
		e.preventDefault();
		if (!window.confirm(i18n.confirmRollback)) {
			return;
		}
		var $btn = $(this);
		feedback('removal', '', '');
		track(post('wpcf_gf_rollback_start'), $btn).done(function (response) {
			if (response && response.success) {
				renderRollback(response.data.state);
			} else if (response && response.data) {
				feedback('removal', response.data.message || i18n.requestFailed, 'error');
				renderRollback(response.data.state);
			}
		});
	});

	// Keep Enter in the confirmation field from submitting the settings form.
	$roots.on('keydown', 'input', function (e) {
		if (e.key === 'Enter') {
			e.preventDefault();
		}
	});

	// The settings tab loads its state right away; the modal loads it when opened.
	refreshSync();
	refreshRemoval();
	refreshRollback();
});
