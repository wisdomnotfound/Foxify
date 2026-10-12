"use strict";

/*
|--------------------------------------------------------------------------
| FOXIFY — LOGIN INTERACTIONS
|--------------------------------------------------------------------------
| JavaScript handles the interface.
| PHP handles authentication and database access.
*/

const loginForm = document.getElementById("loginForm");
const emailInput = document.getElementById("email");
const passwordInput = document.getElementById("password");
const passwordToggle = document.getElementById("passwordToggle");
const formMessage = document.getElementById("formMessage");


/* Show / hide password */

if (passwordToggle && passwordInput) {
    passwordToggle.addEventListener("click", () => {
        const showPassword = passwordInput.type === "password";

        passwordInput.type = showPassword ? "text" : "password";
        passwordToggle.textContent = showPassword ? "HIDE" : "SHOW";

        passwordToggle.setAttribute(
            "aria-pressed",
            String(showPassword)
        );

        passwordToggle.setAttribute(
            "aria-label",
            showPassword ? "Hide password" : "Show password"
        );
    });
}


/* Clear old feedback when the user edits the form */

[emailInput, passwordInput].forEach((input) => {
    if (!input || !formMessage) {
        return;
    }

    input.addEventListener("input", () => {
        formMessage.textContent = "";
        formMessage.removeAttribute("data-state");
    });
});

/*
IMPORTANT:
Do not add a submit handler that calls event.preventDefault().
The browser must submit the form to login.php.
*/