"use strict";

/*
|--------------------------------------------------------------------------
| FOXIFY - REGISTRATION INTERACTIONS
|--------------------------------------------------------------------------
| JavaScript handles interface behavior.
| PHP handles account creation and server-side validation.
*/

const registerForm = document.getElementById("registerForm");
const passwordInput = document.getElementById("password");
const confirmPasswordInput = document.getElementById("confirmPassword");
const formMessage = document.getElementById("formMessage");


/*
|--------------------------------------------------------------------------
| SHOW / HIDE PASSWORD
|--------------------------------------------------------------------------
*/

document.querySelectorAll("[data-password-toggle]").forEach((button) => {
    const input = document.getElementById(
        button.dataset.passwordToggle
    );

    if (!input) {
        return;
    }

    button.addEventListener("click", () => {
        const showPassword = input.type === "password";

        input.type = showPassword ? "text" : "password";
        button.textContent = showPassword ? "HIDE" : "SHOW";

        button.setAttribute(
            "aria-pressed",
            String(showPassword)
        );

        button.setAttribute(
            "aria-label",
            showPassword ? "Hide password" : "Show password"
        );
    });
});


/*
|--------------------------------------------------------------------------
| PASSWORD REQUIREMENTS CHECKLIST
|--------------------------------------------------------------------------
*/

function updatePasswordRules() {
    if (!passwordInput) {
        return;
    }

    const password = passwordInput.value;

    const rules = {
        length:
            password.length >= 8 &&
            new TextEncoder().encode(password).length <= 72,

        letter: /[A-Za-z]/.test(password),

        number: /[0-9]/.test(password)
    };

    Object.entries(rules).forEach(([name, isMet]) => {
        const item = document.querySelector(
            `[data-password-rule="${name}"]`
        );

        if (item) {
            item.classList.toggle("is-met", isMet);
        }
    });
}


/*
|--------------------------------------------------------------------------
| CLEAR OLD FEEDBACK WHEN THE USER EDITS THE FORM
|--------------------------------------------------------------------------
*/

function clearFormMessage() {
    if (!formMessage) {
        return;
    }

    formMessage.textContent = "";
    formMessage.removeAttribute("data-state");
}

if (registerForm) {
    registerForm.addEventListener("input", clearFormMessage);
}

if (passwordInput) {
    passwordInput.addEventListener("input", () => {
        updatePasswordRules();

        if (confirmPasswordInput) {
            confirmPasswordInput.setCustomValidity("");
        }
    });
}

if (confirmPasswordInput) {
    confirmPasswordInput.addEventListener("input", () => {
        confirmPasswordInput.setCustomValidity("");
    });
}


/*
|--------------------------------------------------------------------------
| VALIDATE PASSWORD CONFIRMATION
|--------------------------------------------------------------------------
| If the passwords match, the browser submits the form to PHP.
| Do not prevent valid submissions.
|--------------------------------------------------------------------------
*/

if (registerForm && passwordInput && confirmPasswordInput) {
    registerForm.addEventListener("submit", (event) => {
        confirmPasswordInput.setCustomValidity("");

        if (passwordInput.value !== confirmPasswordInput.value) {
            event.preventDefault();

            confirmPasswordInput.setCustomValidity(
                "Your passwords do not match."
            );

            confirmPasswordInput.reportValidity();

            if (formMessage) {
                formMessage.textContent =
                    "Please make sure both password fields match.";

                formMessage.dataset.state = "error";
            }
        }

        // When passwords match, normal form submission continues to PHP.
    });
}


/*
|--------------------------------------------------------------------------
| INITIALIZE
|--------------------------------------------------------------------------
*/

updatePasswordRules();