'use strict';

for (const code of document.querySelectorAll('.question-markdown code[data-math], .question-markdown pre > code.language-math')) {
    const displayMode = code.classList.contains('language-math');
    const source = code.textContent;
    if (!window.katex || source.length > 2000) {
        continue;
    }
    try {
        const math = document.createElement(displayMode ? 'div' : 'span');
        math.className = 'question-math';
        window.katex.render(source, math, {
            displayMode,
            output: 'mathml',
            trust: false,
            strict: 'error',
            maxExpand: 200,
            maxSize: 20
        });
        (displayMode ? code.parentElement : code).replaceWith(math);
    } catch {
        code.title = '数式を表示できません。';
    }
}

for (const img of document.querySelectorAll('.question-markdown img.question-image')) {
    const replaceImage = () => {
        const message = document.createElement('span');
        message.textContent = '画像を表示できません。' + img.alt;
        img.replaceWith(message);
    };
    img.addEventListener('error', replaceImage, {once: true});
    if (img.complete && img.naturalWidth === 0) {
        replaceImage();
    }
}

for (const button of document.querySelectorAll('button[data-question-video]')) {
    button.addEventListener('click', () => {
        const frame = document.createElement('iframe');
        frame.title = '解説動画';
        frame.className = 'question-video';
        frame.referrerPolicy = 'strict-origin-when-cross-origin';
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
        frame.allowFullscreen = true;
        frame.src = button.dataset.questionVideo;
        button.after(frame);
        button.remove();
    }, {once: true});
}
