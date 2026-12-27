"use strict";

const capabilityForm = document.querySelector(".profile-capability-form");
if (capabilityForm) {
    const category = capabilityForm.elements.category_id;
    const operation = capabilityForm.elements.request_type;
    const risk = capabilityForm.elements.requested_can_handle_high_risk;
    const operationNote = capabilityForm.querySelector("#capability-operation-note");
    const riskField = capabilityForm.querySelector("[data-capability-risk-field]");
    const scopeNote = capabilityForm.querySelector("#capability-scope-note");
    const removalNote = capabilityForm.querySelector("[data-capability-removal-note]");
    const submit = capabilityForm.querySelector('button[type="submit"]');

    function updateRisk(previous = "") {
        const { capability, highRisk } = category.selectedOptions[0].dataset;
        const showRisk = operation.value === "ADD" || operation.value === "UPDATE";
        const choices = operation.value === "UPDATE" && capability === "APPROVED"
            ? [highRisk === "1" ? "0" : "1"]
            : ["0", "1"];
        risk.replaceChildren(new Option("Choose an option", ""));
        if (showRisk) {
            for (const value of choices) risk.add(new Option(value === "1" ? "Yes" : "No", value));
            if (choices.includes(previous)) risk.value = previous;
        }
        riskField.hidden = !showRisk;
        risk.disabled = !showRisk;
        risk.required = showRisk;
        scopeNote.hidden = !choices.includes("1");
        removalNote.hidden = operation.value !== "DEACTIVATE";
        submit.disabled = !operation.value;
    }

    function updateOperations(previous = "", previousRisk = "") {
        const { active, capability, highRisk, pending } = category.selectedOptions[0].dataset;
        operation.replaceChildren(new Option("Choose change", ""));
        operationNote.textContent = "";
        if (category.value) {
            if (pending === "1") {
                operationNote.textContent = "Change awaiting review";
            } else if (capability === "APPROVED") {
                operationNote.textContent = `Current high-risk permission: ${highRisk === "1" ? "Yes" : "No"}.`;
                if (active === "1") operation.add(new Option("Change high-risk permission", "UPDATE"));
                operation.add(new Option("Remove category capability", "DEACTIVATE"));
            } else if (active === "1" && capability === "INACTIVE") {
                operation.add(new Option("Restore category capability", "UPDATE"));
            } else if (active === "1" && !capability) {
                operation.add(new Option("Add category capability", "ADD"));
            } else {
                operationNote.textContent = "No change available";
            }
        }
        operationNote.hidden = !operationNote.textContent;
        operation.disabled = operation.options.length === 1;
        if (Array.from(operation.options).some(option => option.value === previous)) operation.value = previous;
        updateRisk(previousRisk);
    }

    category.addEventListener("change", () => updateOperations());
    operation.addEventListener("change", () => updateRisk());
    updateOperations(capabilityForm.dataset.operation, capabilityForm.dataset.risk);
}
