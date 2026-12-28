for (const button of document.querySelectorAll('[data-zb-copy]')) {
    if (!navigator.clipboard?.writeText) {
        button.hidden = true;
        continue;
    }
    const label = button.textContent.trim();
    let timer;
    button.addEventListener('click', async () => {
        const code = button.previousElementSibling;
        try {
            await navigator.clipboard.writeText(code.textContent);
            button.textContent = button.dataset.copied;
            clearTimeout(timer);
            timer = setTimeout(() => { button.textContent = label; }, 1800);
        } catch {
            const range = document.createRange();
            range.selectNodeContents(code);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }
    });
}

