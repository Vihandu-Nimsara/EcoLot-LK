(function () {
    "use strict";

    const password = document.querySelector("#password");
    const passwordToggle = document.querySelector("[data-password-toggle]");

    passwordToggle?.addEventListener("click", () => {
        if (!password) return;

        const willShow = password.type === "password";
        password.type = willShow ? "text" : "password";
        passwordToggle.setAttribute("aria-pressed", String(willShow));
        passwordToggle.setAttribute("aria-label", willShow ? "Hide password" : "Show password");
        password.focus();
    });
}());
