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

    /* Mode popup: "Migrate to Growfund" asks for the mode before submitting. */
    const $modal = $('#wpcf-migration-mode-modal');
    const $modalConfirm = $('#wpcf-migration-mode-confirm');

    var submitting = false;

    // The user must pick a mode themselves: nothing is preselected.
    function selectedMode() {
        return $modal.find('input[name="wpcf_gf_mode"]:checked').val() || '';
    }

    function updateModalConfirm() {
        var ready = selectedMode() !== '';
        $modalConfirm.prop('disabled', submitting || !ready).toggleClass('active', ready);
    }

    function openModal() {
        $modal.find('input[name="wpcf_gf_mode"]').prop('checked', false);
        updateModalConfirm();
        $modal.removeAttr('hidden');
        $('body').addClass('wpcf-migration-modal-open');
        $modal.find('input[name="wpcf_gf_mode"]').first().trigger('focus');
    }

    function closeModal() {
        if (submitting) {
            return;
        }
        $modal.attr('hidden', true);
        $('body').removeClass('wpcf-migration-modal-open');
        $confirmBtn.trigger('focus');
    }

    $confirmBtn.on('click', function (e) {
        e.preventDefault();
        if (!$checkbox.prop('checked')) {
            return;
        }
        openModal();
    });

    $modal.on('click', '[data-modal-close]', function (e) {
        e.preventDefault();
        closeModal();
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && !$modal.is('[hidden]')) {
            closeModal();
        }
    });

    $modal.on('change', 'input[name="wpcf_gf_mode"]', updateModalConfirm);

    $modalConfirm.on('click', function (e) {
        e.preventDefault();
        if (!selectedMode()) {
            return;
        }
        submitting = true;
        $(this).prop('disabled', true).addClass('loading');
        $modal.find('[data-modal-close]').prop('disabled', true);
        $confirmBtn.prop('disabled', true).addClass('loading');
        $(this).closest('form').trigger('submit');
    });

    $cancelBtn.on('click', function (e) {
        e.preventDefault();
        $cancelInput.val(1);
        $(this).closest('form').trigger('submit');
        $notice.fadeOut(200);
    });
});