(() => {
    'use strict';
    const form = document.getElementById('pickup-review');
    if (!form) return;

    document.querySelectorAll('.request-review-options').forEach(options => {
        const request = options.closest('details');
        const correction = options.querySelector('input[value="CORRECT"]');
        const reason = options.querySelector('textarea');
        const update = () => { reason.required = correction.checked; };
        options.addEventListener('change', update);
        options.addEventListener('invalid', () => { request.open = true; }, true);
        update();
    });

    form.addEventListener('submit', () => {
        form.querySelector('button[type="submit"]').disabled = true;
    });
})();
