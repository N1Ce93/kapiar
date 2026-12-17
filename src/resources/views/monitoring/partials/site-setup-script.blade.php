const siteForm = add.querySelector('form');
const siteFields = document.getElementById('site-fields');
const siteProgress = document.getElementById('site-progress');
const sitePreview = document.getElementById('site-preview');
const siteError = siteForm.querySelector('[role="alert"]');
const recheck = document.getElementById('recheck-site');
const siteSubmit = siteForm.querySelector('[type="submit"]');
const modes = siteForm.querySelectorAll('[data-mode]');
const fields = siteForm.elements;
let manual = false;
let revision = 0;

function showSiteFields(visible) {
    siteFields.hidden = siteFields.disabled = !visible;
    recheck.hidden = !visible;
    recheck.textContent = manual ? 'Перевірити налаштування' : 'Перевірити повторно';
    siteSubmit.textContent = visible ? 'Додати сайт' : 'Перевірити сайт';
    for (const label of siteFields.querySelectorAll('[data-source]')) {
        label.hidden = label.querySelector('input').disabled = label.dataset.source !== fields.source_type.value;
    }
}

function changeMode(isManual) {
    revision++;
    manual = isManual;
    siteSubmit.disabled = recheck.disabled = false;
    fields.base_url.readOnly = false;
    sitePreview.hidden = siteError.hidden = true;
    for (const button of modes) {
        button.setAttribute('aria-pressed', String((button.dataset.mode === 'manual') === manual));
    }
    showSiteFields(manual);
    siteProgress.textContent = manual
        ? 'Заповніть поля самостійно. Перевіряти налаштування перед додаванням необов’язково.'
        : 'Знайдемо RSS або список статей. Сайт буде додано лише після підтвердження.';
}

for (const button of modes) {
    button.addEventListener('click', () => changeMode(button.dataset.mode === 'manual'));
}
add.addEventListener('close', () => {
    siteForm.reset();
    changeMode(false);
});
fields.base_url.addEventListener('input', () => {
    if (!manual) changeMode(false);
    else sitePreview.hidden = true;
});
siteFields.addEventListener('input', () => {
    siteError.hidden = sitePreview.hidden = true;
    siteProgress.textContent = 'Параметри змінено. Можна перевірити їх або одразу додати сайт.';
    showSiteFields(true);
});
recheck.addEventListener('click', previewSite);

async function previewSite() {
    if (!siteForm.reportValidity()) return;
    const current = ++revision;
    const body = new FormData(siteForm);
    body.delete('confirm');
    sitePreview.hidden = siteError.hidden = true;
    siteFields.disabled = siteSubmit.disabled = recheck.disabled = fields.base_url.readOnly = true;
    siteProgress.textContent = 'Перевіряємо сайт…';
    try {
        const { status_url } = await request('{{ route('monitoring.sources.preview', [], false) }}', { method: 'POST', body });
        while (current === revision) {
            const result = await request(status_url);
            if (current !== revision) return;
            if (result.state === 'pending' || result.state === 'running') {
                siteProgress.textContent = result.message;
                await new Promise(resolve => setTimeout(resolve, 2000));
                continue;
            }
            if (result.state !== 'preview') throw new Error(result.message);
            for (const [name, value] of Object.entries(result.settings)) {
                fields.namedItem(name).value = value ?? '';
            }
            showSiteFields(true);
            siteProgress.textContent = `Джерело: ${result.settings.source_type.toUpperCase()}. Перегляньте або змініть налаштування перед додаванням.`;
            const scope = result.settings.source_type === 'rss' ? 'У стрічці' : 'На першій сторінці';
            document.getElementById('site-count').textContent = `${scope} знайдено статей: ${result.count} · показано ${result.articles.length}`;
            const list = sitePreview.querySelector('ol');
            list.replaceChildren();
            for (const article of result.articles) {
                const item = document.createElement('li');
                const link = document.createElement('a');
                link.textContent = article.title;
                link.href = article.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                item.append(link);
                list.append(item);
            }
            document.getElementById('selector-warning').hidden = !result.selector_fallback;
            document.getElementById('site-text').textContent = result.text
                ? (result.excerpt_only ? 'Зі стрічки: ' : '') + result.text
                : 'Не вдалося прочитати текст. Перевірте перше посилання.';
            sitePreview.hidden = false;
            return;
        }
    } catch (error) {
        if (current !== revision) return;
        siteProgress.textContent = 'Перевірку не завершено. Можна налаштувати джерело вручну.';
        siteError.textContent = error instanceof TypeError || error instanceof SyntaxError
            ? 'Не вдалося отримати відповідь. Спробуйте ще раз.' : error.message;
        siteError.hidden = false;
    } finally {
        if (current === revision) {
            siteFields.disabled = siteFields.hidden;
            siteSubmit.disabled = recheck.disabled = fields.base_url.readOnly = false;
        }
    }
}
