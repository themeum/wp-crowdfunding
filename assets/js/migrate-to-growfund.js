/**
 * "Migrate to Growfund" admin notice and its modal.
 *
 * The modal has two views: choose the Growfund mode (first run only), then the
 * migration progress. The progress view is driven by growfund-migration.js,
 * which listens to the events triggered here:
 *  - wpcf-gf-setup (mode): install/activate Growfund, then start in this mode;
 *  - wpcf-gf-open: the progress view was opened, load the current state.
 * It triggers wpcf-gf-choose-mode when a run must be started but no mode is known.
 */
jQuery(document).ready(function ($) {
    const $checkbox = $('#wpcf-migration-consent-checkbox-input');
    const $confirmBtn = $('#wpcf-migration-confirm-btn');
    const $cancelBtn = $('#wpcf-migration-cancel-btn');
    const $notice = $('#wpcf-migration-notice');
    const $cancelInput = $('#wpcf-migration-cancel-input');

    $checkbox.prop('disabled', false);

    $checkbox.on('change', function () {
        const isChecked = $(this).is(':checked');

        $confirmBtn.prop('disabled', !isChecked);

        if (isChecked) {
            $confirmBtn.addClass('active');
            $checkbox.val(1);
        } else {
            $confirmBtn.removeClass('active');
            $checkbox.val(0);
        }
    });

    /* ---------- Modal ---------- */

    const $modal = $('#wpcf-migration-mode-modal');
    const $modeView = $modal.find('[data-view="mode"]');
    const $progressView = $modal.find('[data-view="progress"]');
    const $modalConfirm = $('#wpcf-migration-mode-confirm');

    // Once a run exists, the notice button opens the progress view directly.
    var hasRun = String($modal.data('has-run')) === '1';

    // The user must pick a mode themselves: nothing is preselected.
    function selectedMode() {
        return $modeView.find('input[name="wpcf_gf_mode"]:checked').val() || '';
    }

    function updateModalConfirm() {
        var ready = selectedMode() !== '';
        $modalConfirm.prop('disabled', !ready).toggleClass('active', ready);
    }

    function showView(view) {
        var progress = view === 'progress';
        $modeView.attr('hidden', progress ? true : null);
        $progressView.attr('hidden', progress ? null : true);
        $modal.attr('aria-labelledby', progress ? 'wpcf-gf-migrate-title' : 'wpcf-migration-mode-title');
        $modal.find('.wpcf-migration-modal-dialog').toggleClass('is-progress', progress);

        if (progress) {
            $progressView.find('[data-modal-close]').trigger('focus');
        } else {
            $modeView.find('input[name="wpcf_gf_mode"]').prop('checked', false);
            updateModalConfirm();
            $modeView.find('input[name="wpcf_gf_mode"]').first().trigger('focus');
        }
    }

    function openModal(view) {
        $modal.removeAttr('hidden');
        $('body').addClass('wpcf-migration-modal-open');
        showView(view);
        if (view === 'progress') {
            $(document).trigger('wpcf-gf-open');
        }
    }

    // Closing never stops a running migration: the batch loop keeps going while
    // the page is open, and the notice button reopens the progress view.
    function closeModal() {
        // After a completed migration the notice no longer applies and the
        // removal tab is available: reload so the page reflects that.
        if ($progressView.attr('data-completed') === '1') {
            window.location.reload();
            return;
        }
        $modal.attr('hidden', true);
        $('body').removeClass('wpcf-migration-modal-open');
        $confirmBtn.trigger('focus');
    }

    $confirmBtn.on('click', function (e) {
        e.preventDefault();
        if (hasRun) {
            openModal('progress');
            return;
        }
        if (!$checkbox.prop('checked')) {
            return;
        }
        openModal('mode');
    });

    $modal.on('click', '[data-modal-close]', function (e) {
        e.preventDefault();
        closeModal();
    });

    // Only the Cancel / Close buttons close the modal: clicking outside it or
    // pressing Escape does nothing, so a choice or a run is never dismissed by accident.

    $modeView.on('change', 'input[name="wpcf_gf_mode"]', updateModalConfirm);

    $modalConfirm.on('click', function (e) {
        e.preventDefault();
        var mode = selectedMode();
        if (!mode) {
            return;
        }
        hasRun = true;
        showView('progress');
        $(document).trigger('wpcf-gf-setup', [mode]);
    });

    // The progress view needs a mode to start a run (e.g. after a failed setup).
    $(document).on('wpcf-gf-choose-mode', function () {
        if ($modal.is('[hidden]')) {
            openModal('mode');
        } else {
            showView('mode');
        }
    });

    $cancelBtn.on('click', function (e) {
        e.preventDefault();
        $cancelInput.val(1);
        $(this).closest('form').trigger('submit');
        $notice.fadeOut(200);
    });
});
