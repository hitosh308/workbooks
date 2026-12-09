"use strict";

const answer = document.querySelector("#question-answer");
document.addEventListener("submit", (event) => {
    if (event.target.closest("[data-practice-previous]") && answer?.querySelector("input:checked")) {
        if (!window.confirm("前の問題へ移動すると、確定していない回答や自信度が失われます。移動しますか？")) {
            event.preventDefault();
        }
    }
});
