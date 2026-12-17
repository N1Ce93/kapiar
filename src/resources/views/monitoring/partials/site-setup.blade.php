<div class="site-modes" role="group" aria-label="Спосіб налаштування">
    <button type="button" aria-pressed="true" data-mode="auto">Автоматично</button>
    <button type="button" aria-pressed="false" data-mode="manual">Вручну</button>
</div>
<label>
    Адреса сайту
    <input name="base_url" required maxlength="255" autofocus autocapitalize="none" spellcheck="false"
           placeholder="https://example.com/">
</label>
<p class="hint" id="site-progress" role="status">Знайдемо RSS або список статей. Сайт буде додано лише після підтвердження.</p>
<fieldset id="site-fields" disabled hidden>
    <input type="hidden" name="confirm" value="1">
    <label>
        Назва
        <input name="name" maxlength="255" placeholder="За замовчуванням — домен сайту">
    </label>
    <label>
        Тип джерела
        <select name="source_type">
            <option value="html">HTML</option>
            <option value="rss">RSS / Atom</option>
        </select>
    </label>
    <label class="full" data-source="rss">
        Адреса RSS-стрічки (feed_url)
        <input name="feed_url" type="url" maxlength="255" required placeholder="https://example.com/feed/">
    </label>
    <label class="full" data-source="html">
        Сторінка зі списком статей (listing_url)
        <input name="listing_url" type="url" maxlength="255" required placeholder="https://example.com/news/">
    </label>
    <label class="full">
        CSS-селектор тексту статті (content_selector)
        <input name="content_selector" maxlength="1000" spellcheck="false" placeholder="Автоматично · приклад: main .article-body">
    </label>
    <label class="full" data-source="html">
        Шаблон шляху статті (article_url_pattern)
        <input name="article_url_pattern" maxlength="1000" spellcheck="false" placeholder="Стандартний відбір · приклад: ~^/news/[0-9]+$~u">
    </label>
    <p class="hint full">Селектор і шаблон необов’язкові. Після збереження завантажимо історію без сповіщень.</p>
</fieldset>
<section id="site-preview" hidden aria-label="Попередній перегляд">
    <strong id="site-count"></strong>
    <ol></ol>
    <strong>Фрагмент першої статті</strong>
    <p class="recovery-error" id="selector-warning" hidden>Селектор не застосовано до першої статті. Показано текст, знайдений автоматично.</p>
    <p id="site-text"></p>
</section>
