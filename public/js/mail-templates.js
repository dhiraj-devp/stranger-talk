(function () {
    const cards = document.querySelectorAll('[data-template-card]');
    if (!cards.length) return;

    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const dirtyForms = new Set();

    window.addEventListener('beforeunload', function (event) {
        if (dirtyForms.size === 0) return;
        event.preventDefault();
        event.returnValue = '';
    });

    function copyText(text, btn) {
        const original = btn.getAttribute('data-label') || btn.textContent;
        const done = function () {
            btn.textContent = 'Copied';
            window.setTimeout(function () { btn.textContent = original; }, 1400);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(done);
            return;
        }
        const temp = document.createElement('textarea');
        temp.value = text;
        temp.setAttribute('readonly', '');
        document.body.appendChild(temp);
        temp.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(temp);
        done();
    }

    cards.forEach(function (card) {
        const form = card.querySelector('form[data-template-form]');
        const badge = card.querySelector('[data-dirty-badge]');
        const frame = card.querySelector('[data-preview-frame]');
        const subjectOut = card.querySelector('[data-preview-subject]');
        const previewUrl = card.getAttribute('data-preview-url');
        const csrfInput = form ? form.querySelector('input[name="_token"]') : null;
        const token = (csrfInput && csrfInput.value) || (csrfMeta && csrfMeta.content) || '';

        let timer = null;
        let seq = 0;

        function markDirty(state) {
            if (!form) return;
            if (state) dirtyForms.add(form);
            else dirtyForms.delete(form);
            if (badge) {
                badge.hidden = !state;
            }
        }

        async function refreshPreview() {
            if (!form || !frame || !previewUrl) return;
            const currentSeq = ++seq;
            const data = new FormData(form);
            try {
                const response = await fetch(previewUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': token,
                    },
                    body: data,
                });
                if (!response.ok || currentSeq !== seq) return;
                const json = await response.json();
                if (currentSeq !== seq) return;
                if (subjectOut) subjectOut.textContent = json.subject || '';
                if (typeof json.html === 'string') frame.setAttribute('srcdoc', json.html);
            } catch (e) {}
        }

        if (form) {
            form.addEventListener('input', function () {
                markDirty(true);
                clearTimeout(timer);
                timer = setTimeout(refreshPreview, 280);
            });
            form.addEventListener('submit', function () {
                markDirty(false);
            });
        }

        card.querySelectorAll('[data-copy-token]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                copyText(btn.getAttribute('data-copy-token') || '', btn);
            });
        });

        refreshPreview();
    });
})();
