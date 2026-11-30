(function () {
    "use strict";

    const body = document.body;
    const navToggle = document.querySelector("[data-nav-toggle]");
    const navClose = document.querySelector("[data-nav-close]");
    const dialog = document.querySelector("[data-workspace-dialog]");
    const form = dialog?.querySelector("[data-dialog-form]");
    const title = dialog?.querySelector("[data-dialog-title]");
    const eyebrow = dialog?.querySelector("[data-dialog-eyebrow]");
    const description = dialog?.querySelector("[data-dialog-description]");
    const fields = dialog?.querySelector("[data-dialog-fields]");
    const confirmButton = dialog?.querySelector("[data-dialog-confirm]");
    let activeTrigger = null;

    function initialiseFilters() {
        document.querySelectorAll("[data-client-filter]").forEach((filterForm) => {
            const rows = Array.from(document.querySelectorAll(filterForm.dataset.rows || ""));
            const empty = document.querySelector(filterForm.dataset.empty || "");
            const result = document.querySelector(filterForm.dataset.result || "");
            const apply = () => {
                const search = String(filterForm.elements.search?.value || "").trim().toLowerCase();
                const quickFilters = Array.from(filterForm.querySelectorAll("[data-filter-name][aria-pressed='true']"));
                let visible = 0;
                rows.forEach((row) => {
                    const textMatch = !search || String(row.dataset.search || "").toLowerCase().includes(search);
                    const selectMatch = Array.from(filterForm.querySelectorAll("select[name]")).every((select) => !select.value || row.dataset[select.name] === select.value);
                    const quickMatch = quickFilters.every((button) => !button.dataset.filterValue || row.dataset[button.dataset.filterName] === button.dataset.filterValue);
                    const filtersMatch = selectMatch && quickMatch;
                    row.hidden = !(textMatch && filtersMatch);
                    if (!row.hidden) visible += 1;
                });
                if (empty) empty.hidden = visible !== 0;
                if (result) result.textContent = `${visible} ${visible === 1 ? "record" : "records"} shown`;
            };
            filterForm.addEventListener("submit", (event) => { event.preventDefault(); apply(); });
            filterForm.addEventListener("input", apply);
            filterForm.addEventListener("change", apply);
            filterForm.addEventListener("reset", () => requestAnimationFrame(apply));
            filterForm.addEventListener("click", (event) => {
                const button = event.target.closest("[data-filter-name]");
                if (!button) return;
                filterForm.querySelectorAll(`[data-filter-name="${button.dataset.filterName}"]`).forEach((item) => item.setAttribute("aria-pressed", String(item === button)));
                apply();
            });
            apply();
        });
    }

    const escapeHtml = (value) => String(value ?? "").replace(/[&<>'"]/g, (character) => ({
        "&": "&amp;", "<": "&lt;", ">": "&gt;", "'": "&#39;", '"': "&quot;"
    }[character]));

    function setNavigation(open) {
        body.classList.toggle("nav-open", open);
        navToggle?.setAttribute("aria-expanded", String(open));
    }

    function configFor(trigger) {
        if (trigger.dataset.adminDialog !== "view-user") return null;
        const name = escapeHtml(trigger.dataset.name);
        return { eyebrow: "System user", title: "Account Information", description: "Review this protected or self-registered account.", confirm: "Close", fields: `<div class="dialog-summary"><div><span>Name</span><strong>${name}</strong></div><div><span>Role</span><strong>${escapeHtml(trigger.dataset.role)}</strong></div><div><span>Email</span><strong>${escapeHtml(trigger.dataset.email)}</strong></div><div><span>Phone</span><strong>${escapeHtml(trigger.dataset.phone)}</strong></div><div><span>Identifier</span><strong>${escapeHtml(trigger.dataset.identifier)}</strong></div></div>` };
    }

    function closeDialog() {
        if (!dialog) return;
        dialog.hidden = true;
        body.style.overflow = "";
        document.querySelector(".app-layout")?.removeAttribute("inert");
        form?.reset();
        activeTrigger?.focus();
        activeTrigger = null;
    }

    function openDialog(trigger) {
        if (!dialog || !fields || !confirmButton) return;
        const config = configFor(trigger);
        if (!config) return;
        activeTrigger = trigger;
        dialog.dataset.userDialog = "true";
        eyebrow.textContent = config.eyebrow;
        title.textContent = config.title;
        description.textContent = config.description;
        fields.innerHTML = config.fields;
        confirmButton.textContent = config.confirm;
        confirmButton.classList.toggle("reject-btn", Boolean(config.danger));
        confirmButton.classList.toggle("approve-btn", !config.danger);
        dialog.hidden = false;
        body.style.overflow = "hidden";
        document.querySelector(".app-layout")?.setAttribute("inert", "");
        dialog.querySelector("input, select, textarea, [data-dialog-close]")?.focus();
    }

    navToggle?.addEventListener("click", () => setNavigation(!body.classList.contains("nav-open")));
    navClose?.addEventListener("click", () => setNavigation(false));

    document.addEventListener("click", (event) => {
        const trigger = event.target.closest("[data-admin-dialog]");
        if (trigger) {
            openDialog(trigger);
        }
        if (event.target.closest("[data-dialog-close]") || event.target === dialog) closeDialog();
    });

    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
            if (dialog && !dialog.hidden) closeDialog(); else setNavigation(false);
            return;
        }
        if (event.key === "Tab" && dialog && !dialog.hidden) {
            const focusable = Array.from(dialog.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href]'));
            if (!focusable.length) return;
            const first = focusable[0]; const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
    });

    form?.addEventListener("submit", (event) => {
        event.preventDefault();
        closeDialog();
    });
    initialiseFilters();
    document.querySelector("[data-print-report]")?.addEventListener("click", () => window.print());
}());
