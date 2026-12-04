"use strict";

const draft = document.querySelector("#mock-draft");
if (draft) {
    const selections = () => JSON.stringify(Array.from(new FormData(draft).entries()));
    const saved = selections();
    let saving = false;
    draft.addEventListener("submit", () => {
        saving = true;
    });
    document.addEventListener("submit", (event) => {
        if (event.target !== draft && selections() !== saved) {
            event.preventDefault();
            document.querySelector("#mock-unsaved").textContent =
                "未保存の変更があります。仮回答を保存するか、回答を解除してください。";
        }
    });
    window.addEventListener("beforeunload", (event) => {
        if (!saving && selections() !== saved) {
            event.preventDefault();
            event.returnValue = true;
        }
    });
}
