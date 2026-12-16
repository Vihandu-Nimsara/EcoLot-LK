(() => {
    const toggle = document.querySelector('[data-nav-toggle]');
    const overlay = document.querySelector('[data-nav-close]');
    const sidebar = document.querySelector('.sidebar');
    const content = document.querySelector('.main-content');
    const mobile = window.matchMedia('(max-width: 700px)');
    if (!toggle || !overlay || !sidebar || !content) return;

    function setOpen(open) {
        document.body.classList.toggle('nav-open', open);
        toggle.setAttribute('aria-expanded', String(open));
        content.inert = open;
        if (open) {
            (sidebar.querySelector('.nav-item.active') || sidebar.querySelector('.nav-item'))?.focus();
        } else if (mobile.matches) {
            toggle.focus();
        }
    }

    toggle.addEventListener('click', () => setOpen(true));
    overlay.addEventListener('click', () => setOpen(false));
    mobile.addEventListener('change', () => {
        if (content.inert) setOpen(false);
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && content.inert) setOpen(false);
    });
})();
