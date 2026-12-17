<dialog id="add-dialog" class="source-dialog {{ $active === 'sites' ? 'site-dialog' : '' }}" aria-labelledby="add-title">
    <form method="POST" action="{{ route('monitoring.sources.store', $active, false) }}">
        @csrf
        <h2 id="add-title">{{ $addLabel }}</h2>
        @if ($active === 'sites')
            @include('monitoring.partials.site-setup')
        @else
            <label>
                Посилання або @username
                <input name="address" required maxlength="255" autofocus autocapitalize="none" spellcheck="false"
                    placeholder="{{ $active === 'telegram' ? 'https://t.me/channel' : 'https://www.instagram.com/profile/' }}">
            </label>
            <label>
                Назва (необов’язково)
                <input name="name" maxlength="255" placeholder="Визначимо автоматично">
            </label>
            <p class="hint">
                {{ $active === 'telegram' ? 'Доступні лише публічні Telegram-канали.' : 'Потрібен акаунт Business або Creator, доступний через Meta.' }}
                Попередні публікації завантажимо без сповіщень.
            </p>
        @endif
        <p class="recovery-error" role="alert" hidden></p>
        <div class="source-actions">
            <button type="button" class="filter-reset">Скасувати</button>
            @if ($active === 'sites')
                <button type="button" class="filter-reset" id="recheck-site" hidden>Перевірити повторно</button>
            @endif
            <button type="submit" class="filter-button">{{ $active === 'sites' ? 'Перевірити сайт' : 'Додати' }}</button>
        </div>
    </form>
</dialog>

<dialog id="delete-dialog" class="source-dialog" aria-labelledby="delete-title" aria-describedby="delete-warning">
    <form method="POST">
        @csrf
        @method('DELETE')
        <input type="hidden" name="confirm" value="1">
        <h2 id="delete-title">Видалити джерело «<span id="delete-name"></span>»?</h2>
        <p class="hint" id="delete-address"></p>
        <p id="delete-warning">Усі публікації та згадки за весь період буде видалено без можливості відновлення.</p>
        <p class="recovery-error" role="alert" hidden></p>
        <div class="source-actions">
            <button type="button" class="filter-reset" autofocus>Скасувати</button>
            <button type="submit" class="filter-button danger">Видалити</button>
        </div>
    </form>
</dialog>

<script>
    (() => {
        const add = document.getElementById('add-dialog');
        const remove = document.getElementById('delete-dialog');
        const addButton = document.getElementById('add-source');
        const notice = document.getElementById('source-notice');
        const key = 'source-add:{{ $active }}';

        function showNotice(message, state) {
            notice.className = state;
            notice.textContent = message;
            notice.hidden = false;
        }

        async function request(url, options = {}) {
            const response = await fetch(url, { ...options, headers: { Accept: 'application/json' } });
            if (response.redirected || [401, 419].includes(response.status)) {
                throw new Error('Сесію завершено. Оновіть сторінку та увійдіть знову.');
            }
            if (response.status === 404) {
                throw new Error('Джерело не знайдено. Оновіть сторінку.');
            }
            const result = await response.json();
            if (!response.ok) {
                throw new Error([409, 422, 503].includes(response.status) && result.message
                    ? result.message : 'Не вдалося виконати запит. Спробуйте пізніше.');
            }
            return result;
        }

        async function follow(url) {
            addButton.disabled = true;
            try {
                const { state, message } = await request(url);
                showNotice(message, state);
                if (state === 'pending' || state === 'running') {
                    setTimeout(() => follow(url), 3000);
                    return;
                }
                if (state === 'success' || state === 'warning') {
                    sessionStorage.setItem(key, state);
                    location.reload();
                    return;
                }
                sessionStorage.removeItem(key);
            } catch {
                showNotice('Не вдалося отримати результат. Оновіть сторінку для повторної перевірки.', 'error');
            }
            addButton.disabled = false;
        }

        addButton.addEventListener('click', () => add.showModal());
        document.addEventListener('click', event => {
            const button = event.target.closest('.delete-source');
            if (!button) return;
            remove.querySelector('form').action = button.dataset.deleteUrl;
            document.getElementById('delete-name').textContent = button.dataset.name;
            document.getElementById('delete-address').textContent = button.dataset.address;
            remove.showModal();
        });

        @if ($active === 'sites')
            @include('monitoring.partials.site-setup-script')
        @endif

        for (const dialog of [add, remove]) {
            const form = dialog.querySelector('form');
            const error = form.querySelector('[role="alert"]');
            const submit = form.querySelector('[type="submit"]');
            const cancel = form.querySelector('.filter-reset');
            cancel.addEventListener('click', () => dialog.close());
            dialog.addEventListener('cancel', event => {
                if (submit.disabled) event.preventDefault();
            });
            dialog.addEventListener('close', () => { error.hidden = true; });
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (submit.disabled) return;
                @if ($active === 'sites')
                if (dialog === add && siteFields.hidden) {
                    previewSite();
                    return;
                }
                @endif
                submit.disabled = cancel.disabled = true;
                form.inert = true;
                error.hidden = true;
                try {
                    const result = await request(form.action, { method: 'POST', body: new FormData(form) });
                    if (dialog === remove) {
                        location.reload();
                        return;
                    }
                    sessionStorage.setItem(key, result.status_url);
                    dialog.close();
                    form.reset();
                    showNotice('{{ $active === 'sites' ? 'Сайт збережено. Завантаження історії в черзі.' : 'Джерело в черзі на перевірку.' }}', 'pending');
                    follow(result.status_url);
                } catch (exception) {
                    error.textContent = exception instanceof TypeError || exception instanceof SyntaxError
                        ? 'Не вдалося отримати відповідь. Оновіть сторінку й спробуйте ще раз.'
                        : exception.message;
                    error.hidden = false;
                } finally {
                    form.inert = false;
                    submit.disabled = cancel.disabled = false;
                }
            });
        }

        const pending = sessionStorage.getItem(key);
        if (pending === 'success') {
            sessionStorage.removeItem(key);
            showNotice('Джерело додано до моніторингу.', 'success');
        } else if (pending === 'warning') {
            sessionStorage.removeItem(key);
            showNotice('Сайт збережено, але історію не завантажено. Моніторинг вимкнено.', 'error');
        } else if (pending) {
            follow(pending);
        }
    })();
</script>
