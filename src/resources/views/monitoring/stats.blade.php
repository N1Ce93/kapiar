<!DOCTYPE html>
<html lang="uk">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $title }} | {{ config('app.name', 'News Monitor') }}</title>
        <style>
            :root {
                color-scheme: light;
                --bg: #f4fbff;
                --card: #ffffff;
                --card-strong: #eaf6ff;
                --text: #0b2640;
                --muted: #5f7488;
                --line: #cfe7fb;
                --accent: #2998ff;
                --accent-dark: #075a9f;
                --accent-soft: #eaf6ff;
            }

            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                min-height: 100vh;
                background:
                    radial-gradient(circle at 14% 12%, rgba(41, 152, 255, .20), transparent 34rem),
                    radial-gradient(circle at 88% 6%, rgba(41, 152, 255, .10), transparent 26rem),
                    linear-gradient(135deg, #ffffff 0%, var(--bg) 100%);
                color: var(--text);
                font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            }

            a {
                color: inherit;
            }

            .page {
                width: min(1180px, calc(100% - 32px));
                margin: 0 auto;
                padding: 32px 0;
            }

            .hero {
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto;
                gap: 24px;
                align-items: end;
                margin-bottom: 24px;
            }

            .eyebrow {
                margin: 0 0 8px;
                color: var(--accent-dark);
                font-size: 13px;
                font-weight: 800;
                letter-spacing: .1em;
                text-transform: uppercase;
            }

            h1 {
                margin: 0;
                font-size: clamp(34px, 5vw, 64px);
                line-height: .98;
                letter-spacing: -.05em;
            }

            .description {
                max-width: 620px;
                margin: 16px 0 0;
                color: var(--muted);
                font-size: 16px;
                line-height: 1.6;
            }

            .tabs, .months {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
            }

            .tabs {
                justify-content: flex-end;
            }

            .pill {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 40px;
                padding: 0 16px;
                border: 1px solid var(--line);
                border-radius: 999px;
                background: rgba(255, 255, 255, .78);
                color: var(--muted);
                font-size: 14px;
                font-weight: 700;
                text-decoration: none;
                transition: .16s ease;
            }

            .pill:hover, .pill.active {
                border-color: var(--accent);
                background: var(--accent);
                color: white;
            }

            .panel {
                overflow: hidden;
                border: 1px solid rgba(41, 152, 255, .18);
                border-radius: 28px;
                background: rgba(255, 255, 255, .88);
                box-shadow: 0 24px 80px rgba(7, 90, 159, .12);
                backdrop-filter: blur(18px);
            }

            .toolbar {
                display: grid;
                gap: 18px;
                padding: 20px;
                border-bottom: 1px solid var(--line);
                background: rgba(234, 246, 255, .74);
            }

            .filter-group {
                display: grid;
                gap: 10px;
            }

            .toolbar-title {
                margin: 0;
                font-size: 15px;
                font-weight: 800;
            }

            .day-filter {
                display: flex;
                flex-wrap: wrap;
                gap: 10px;
                align-items: end;
            }

            .day-field {
                display: grid;
                gap: 5px;
            }

            .day-field span {
                color: var(--muted);
                font-size: 12px;
                font-weight: 800;
            }

            .day-field select {
                min-width: 112px;
                min-height: 40px;
                padding: 0 34px 0 12px;
                border: 1px solid var(--line);
                border-radius: 12px;
                background: white;
                color: var(--text);
                font: inherit;
                font-size: 14px;
                font-weight: 700;
            }

            .filter-button, .filter-reset {
                display: inline-flex;
                min-height: 40px;
                padding: 0 15px;
                align-items: center;
                justify-content: center;
                border-radius: 12px;
                font: inherit;
                font-size: 14px;
                font-weight: 800;
            }

            .filter-button {
                border: 0;
                background: var(--accent-dark);
                color: white;
                cursor: pointer;
            }

            .filter-reset {
                border: 1px solid var(--line);
                background: rgba(255, 255, 255, .78);
                color: var(--muted);
                text-decoration: none;
            }

            .table-wrap {
                overflow-x: auto;
            }

            table {
                width: 100%;
                border-collapse: collapse;
                min-width: 620px;
            }

            th, td {
                padding: 16px 20px;
                border-bottom: 1px solid var(--line);
                text-align: left;
            }

            th {
                color: var(--muted);
                font-size: 12px;
                font-weight: 900;
                letter-spacing: .08em;
                text-transform: uppercase;
            }

            td {
                font-size: 15px;
            }

            tbody tr:last-child td {
                border-bottom: 0;
            }

            .source {
                display: grid;
                gap: 7px;
            }

            .source-head {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                align-items: center;
            }

            .source-name {
                font-weight: 800;
                overflow-wrap: anywhere;
            }

            .recover-site, .delete-source {
                padding: 6px 12px;
                border: 1px solid var(--accent);
                border-radius: 12px;
                background: var(--accent-soft);
                color: var(--accent-dark);
                font: inherit;
                font-size: 12px;
                font-weight: 800;
                cursor: pointer;
            }

            .delete-source {
                color: #ae2424;
                border-color: #f5cccc;
                background: #fff6f6;
            }

            .delete-source:hover, .filter-button.danger {
                background: #ae2424;
                color: white;
            }

            .source-actions {
                display: flex;
                align-items: end;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 16px;
            }

            .source-toolbar {
                grid-template-columns: 1fr auto;
                align-items: end;
            }

            .source-toolbar .toolbar-title {
                grid-column: 1 / -1;
            }

            .source-dialog {
                width: min(460px, calc(100% - 28px));
                padding: 24px;
                border: 1px solid var(--line);
                border-radius: 22px;
                color: var(--text);
                box-shadow: 0 24px 80px rgba(7, 45, 80, .22);
                overflow-wrap: anywhere;
            }

            .source-dialog::backdrop {
                background: rgba(11, 38, 64, .42);
            }

            .source-dialog form, .source-dialog label {
                display: grid;
                gap: 16px;
                min-width: 0;
            }

            .source-dialog label {
                gap: 6px;
                font-size: 14px;
                font-weight: 700;
            }

            .source-dialog input, .source-dialog select {
                width: 100%;
                min-width: 0;
                border: 1px solid var(--line);
                border-radius: 12px;
                padding: 12px;
                font: inherit;
                font-weight: 400;
                color: var(--text);
                background: white;
            }

            .site-dialog {
                width: min(660px, calc(100% - 28px));
                max-height: 92dvh;
            }

            .site-modes {
                display: flex;
                padding: 4px;
                border-radius: 14px;
                background: var(--accent-soft);
            }

            .site-modes button {
                flex: 1;
                padding: 10px 4px;
                font: inherit;
                font-size: 14px;
                font-weight: 700;
                border: none;
                border-radius: 11px;
                background: transparent;
                color: var(--accent-dark);
                cursor: pointer;
            }

            .site-modes [aria-pressed="true"] {
                color: white;
                background: var(--accent-dark);
            }

            #site-fields {
                display: grid;
                grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
                gap: 14px;
                border: none;
                padding: 0;
                margin: 0;
                min-width: 0;
            }

            #site-fields .full {
                grid-column: 1 / -1;
            }

            #site-preview {
                padding: 16px;
                border-radius: 14px;
                background: var(--accent-soft);
                font-size: 14px;
                line-height: 1.55;
            }

            #site-preview ol {
                margin: 6px 0 14px;
                padding-left: 22px;
                color: var(--accent-dark);
            }

            .site-dialog [hidden] {
                display: none !important;
            }

            .site-dialog .source-actions {
                gap: 8px;
            }

            @media (max-width: 540px) {
                #site-fields {
                    grid-template-columns: minmax(0, 1fr);
                }
                .site-dialog {
                    padding: 16px;
                }
            }

            .source-dialog h2, .source-dialog p, #source-notice {
                margin: 0;
            }

            .source-dialog .hint, #source-notice {
                font-size: 14px;
                line-height: 1.5;
                color: var(--muted);
            }

            #source-notice.error {
                color: #a62020;
            }

            #source-notice.success {
                color: #11733a;
            }

            .source-dialog .filter-reset {
                cursor: pointer;
            }

            .recover-site:disabled, .filter-button:disabled {
                opacity: .6;
                cursor: wait;
            }

            .recovery-error {
                margin: 0;
                color: #a62020;
                font-size: 13px;
                overflow-wrap: anywhere;
            }

            .recovery-success {
                margin: 0 0 20px;
                padding: 16px 20px;
                border-radius: 16px;
                background: #e7f8ef;
                color: #11733a;
            }

            .status-badge {
                display: inline-flex;
                align-items: center;
                min-height: 24px;
                padding: 0 9px;
                border-radius: 999px;
                font-size: 12px;
                font-weight: 900;
            }

            .status-badge.active {
                background: #e7f8ef;
                color: #11733a;
            }

            .status-badge.error {
                background: #fff4db;
                color: #9b5b00;
            }

            .status-badge.paused, .status-badge.initializing {
                background: #e8efff;
                color: #315ca8;
            }

            .status-badge.disabled {
                background: #ffe8e8;
                color: #a62020;
            }

            .source-url {
                color: var(--muted);
                font-size: 13px;
                text-decoration: none;
                word-break: break-all;
            }

            .source-details {
                margin-top: 4px;
            }

            .details-toggle {
                display: inline-flex;
                width: max-content;
                cursor: pointer;
                color: var(--accent-dark);
                font-size: 13px;
                font-weight: 900;
                list-style: none;
            }

            .details-toggle::-webkit-details-marker {
                display: none;
            }

            .details-toggle::after {
                content: '↓';
                margin-left: 6px;
                transition: transform .16s ease;
            }

            .source-details[open] .details-toggle::after {
                transform: rotate(180deg);
            }

            .status-panel {
                display: grid;
                gap: 16px;
                margin-top: 12px;
                padding: 16px;
                border: 1px solid rgba(41, 152, 255, .16);
                border-radius: 20px;
                background: linear-gradient(135deg, rgba(234, 246, 255, .82), rgba(255, 255, 255, .95));
            }

            .status-grid {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 10px;
            }

            .status-item {
                min-width: 0;
                padding: 12px;
                border: 1px solid rgba(207, 231, 251, .9);
                border-radius: 14px;
                background: rgba(255, 255, 255, .74);
            }

            .status-item span, .posts-head span, .post-date, .post-empty {
                color: var(--muted);
                font-size: 12px;
                font-weight: 800;
            }

            .status-item strong {
                display: block;
                margin-top: 5px;
                overflow-wrap: anywhere;
            }

            .status-error {
                padding: 13px 14px;
                border: 1px solid rgba(166, 32, 32, .18);
                border-radius: 16px;
                background: rgba(255, 232, 232, .65);
            }

            .status-error span {
                color: #a62020;
                font-size: 12px;
                font-weight: 900;
            }

            .status-error p {
                margin: 6px 0 0;
                color: #5d1e1e;
                font-size: 13px;
                line-height: 1.5;
                overflow-wrap: anywhere;
            }

            .posts-head {
                display: flex;
                justify-content: space-between;
                gap: 12px;
                align-items: center;
                margin-bottom: 10px;
            }

            .posts-head strong {
                font-size: 14px;
            }

            .post-list {
                display: grid;
                gap: 8px;
            }

            .post-item {
                display: grid;
                gap: 4px;
                padding: 11px 12px;
                border: 1px solid rgba(207, 231, 251, .9);
                border-radius: 14px;
                background: rgba(255, 255, 255, .82);
                text-decoration: none;
            }

            .post-title {
                color: var(--text);
                font-size: 14px;
                font-weight: 800;
                line-height: 1.35;
            }

            .load-more {
                width: max-content;
                margin-top: 10px;
                padding: 10px 14px;
                border: 0;
                border-radius: 999px;
                background: var(--accent-dark);
                color: white;
                cursor: pointer;
                font: inherit;
                font-size: 13px;
                font-weight: 900;
            }

            .load-more:disabled {
                cursor: wait;
                opacity: .72;
            }

            .count {
                width: 180px;
                text-align: right;
                font-size: 24px;
                font-weight: 900;
                letter-spacing: -.03em;
            }

            th.count {
                font-size: 12px;
                letter-spacing: .08em;
            }

            .total {
                display: flex;
                justify-content: space-between;
                gap: 18px;
                align-items: center;
                padding: 24px 28px;
                background: linear-gradient(135deg, var(--accent-dark), var(--accent));
                color: white;
            }

            .total span {
                color: rgba(255, 255, 255, .68);
                font-size: 14px;
                font-weight: 700;
            }

            .total strong {
                font-size: clamp(36px, 8vw, 72px);
                line-height: .9;
                letter-spacing: -.06em;
            }

            .empty {
                padding: 48px 20px;
                color: var(--muted);
                text-align: center;
            }

            @media (max-width: 760px) {
                .page {
                    width: min(100% - 20px, 1180px);
                    padding: 18px 0;
                }

                .hero, .toolbar, .source-toolbar, .total {
                    grid-template-columns: 1fr;
                    align-items: stretch;
                }

                .hero {
                    display: block;
                }

                .tabs {
                    justify-content: flex-start;
                    margin-top: 20px;
                }

                .toolbar, .total {
                    flex-direction: column;
                    align-items: flex-start;
                }

                .day-filter, .day-field, .day-field select, .filter-button, .filter-reset {
                    width: 100%;
                }

                table {
                    min-width: 0;
                    table-layout: fixed;
                }

                th, td {
                    padding: 14px 10px;
                }

                th.count, td.count {
                    width: 85px;
                }

                .source, .source-details {
                    min-width: 0;
                    overflow-wrap: anywhere;
                }

                .status-grid {
                    grid-template-columns: 1fr;
                }

                .pill {
                    flex: 1 1 auto;
                }
            }
        </style>
    </head>
    <body>
        <main class="page">
            <section class="hero">
                <div>
                    <p class="eyebrow">Статистика за період</p>
                    <h1>{{ $title }}</h1>
                    <p class="description">{{ $description }}</p>
                </div>

                <nav class="tabs" aria-label="Розділи моніторингу">
                    <a class="pill {{ $active === 'sites' ? 'active' : '' }}" href="{{ route('monitoring.sites', $periodQuery) }}">Сайти</a>
                    <a class="pill {{ $active === 'telegram' ? 'active' : '' }}" href="{{ route('monitoring.telegram', $periodQuery) }}">Telegram</a>
                    <a class="pill {{ $active === 'instagram' ? 'active' : '' }}" href="{{ route('monitoring.instagram', $periodQuery) }}">Instagram</a>
                    <a class="pill" href="{{ route('monitoring.gmail') }}">Gmail</a>
                </nav>
            </section>

            @if (session('site_recovery_success'))
                <p class="recovery-success" role="status">{{ session('site_recovery_success') }}</p>
            @endif

            @if ($active === 'instagram')
                <section class="status-panel" style="margin-bottom: 24px" aria-label="Підключення Instagram">
                    <strong>Meta OAuth: {{ $instagramConnection['ready'] ? 'Підключено' : 'Потрібне підключення' }}</strong>
                    <div>
                        Акаунт: {{ $instagramConnection['username'] ? '@'.$instagramConnection['username'] : 'Не підключено' }}.
                        Токен дійсний до: {{ $instagramConnection['expires_at'] ?? 'Немає даних' }}.
                        Автоматичні перевірки: {{ $instagramConnection['enabled'] ? 'Увімкнено' : 'Вимкнено (INSTAGRAM_MONITORING_ENABLED=false)' }}.
                    </div>
                    <div>Статус джерела не підтверджує роботу черги або доступність Meta.</div>
                    @if ($instagramConnection['cooldown'])
                        <div role="status">Пауза через квоту API до {{ $instagramConnection['cooldown'] }}.</div>
                    @endif
                    @if ($instagramConnection['last_error'])
                        <p class="recovery-error" role="alert">{{ $instagramConnection['last_error'] }}</p>
                    @endif
                    @if (session('instagram_error'))
                        <p class="recovery-error" role="alert">{{ session('instagram_error') }}</p>
                    @endif
                    @if (session('instagram_success'))
                        <p role="status">{{ session('instagram_success') }}</p>
                    @endif
                    <form method="POST" action="{{ route('monitoring.instagram.connect') }}">
                        @csrf
                        <button class="filter-button" type="submit">{{ $instagramConnection['ready'] ? 'Перепідключити Instagram' : 'Підключити Instagram' }}</button>
                    </form>
                </section>
            @endif

            <section class="panel">
                <div class="toolbar">
                    <div class="filter-group">
                        <p class="toolbar-title">Вибір місяця: тільки останні 6 місяців</p>
                        <nav class="months" aria-label="Місяці">
                            @foreach ($months as $month)
                                <a
                                    class="pill {{ $selectedMonth === $month['key'] ? 'active' : '' }}"
                                    href="{{ route('monitoring.'.$active, ['month' => $month['key']]) }}"
                                >{{ $month['label'] }}</a>
                            @endforeach
                        </nav>
                    </div>

                    <div class="filter-group source-toolbar">
                        <p class="toolbar-title">Додатковий фільтр за днями</p>
                        <form class="day-filter" method="GET" action="{{ route('monitoring.'.$active) }}">
                            <input type="hidden" name="month" value="{{ $selectedMonth }}">
                            <label class="day-field">
                                <span>З дня</span>
                                <select name="from_day" required>
                                    <option value="" disabled @selected($selectedFromDay === null)>Оберіть день</option>
                                    @for ($day = 1; $day <= $daysInMonth; $day++)
                                        <option value="{{ $day }}" @selected($selectedFromDay === $day)>{{ $day }}</option>
                                    @endfor
                                </select>
                            </label>
                            <label class="day-field">
                                <span>По день</span>
                                <select name="to_day" required>
                                    <option value="" disabled @selected($selectedToDay === null)>Оберіть день</option>
                                    @for ($day = 1; $day <= $daysInMonth; $day++)
                                        <option value="{{ $day }}" @selected($selectedToDay === $day)>{{ $day }}</option>
                                    @endfor
                                </select>
                            </label>
                            <button class="filter-button" type="submit">Застосувати</button>
                            @if ($dayFilterActive)
                                <a class="filter-reset" href="{{ route('monitoring.'.$active, ['month' => $selectedMonth]) }}">Весь місяць</a>
                            @endif
                        </form>
                        @php
                            $addLabel = match ($active) {
                                'sites' => 'Додати сайт',
                                'telegram' => 'Додати канал',
                                'instagram' => 'Додати акаунт',
                            };
                        @endphp
                        <button type="button" id="add-source" class="filter-button" aria-haspopup="dialog">+ {{ $addLabel }}</button>
                    </div>
                    <p id="source-notice" role="status" class="success" @if (!session('source_success')) hidden @endif>{{ session('source_success') }}</p>
                </div>

                @if ($rows->isEmpty())
                    <div class="empty">Джерела поки не додані.</div>
                @else
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>{{ $sourceLabel }}</th>
                                    <th class="count">Згадки</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    @php
                                        $postsUrl = match ($active) {
                                            'sites' => route('monitoring.sites.posts', ['site' => $row['id']], false),
                                            'instagram' => route('monitoring.instagram.posts', ['account' => $row['id']], false),
                                            default => route('monitoring.telegram.posts', ['channel' => $row['id']], false),
                                        };
                                    @endphp
                                    <tr>
                                        <td>
                                            <div class="source">
                                                <div class="source-head">
                                                    <span class="source-name">{{ $row['name'] }}</span>
                                                    <span class="status-badge {{ $row['status']['class'] }}">{{ $row['status']['label'] }}</span>
                                                    @if ($active === 'sites' && in_array($row['status']['class'], ['disabled', 'paused'], true))
                                                        <button
                                                            class="recover-site"
                                                            type="button"
                                                            data-recover-url="{{ route('monitoring.sites.recover', ['site' => $row['id']], false) }}"
                                                            aria-describedby="recovery-error-{{ $row['id'] }}"
                                                        >Перевірити та увімкнути</button>
                                                    @endif
                                                    <button type="button" class="delete-source" aria-haspopup="dialog"
                                                        aria-label="Видалити {{ $row['name'] }}"
                                                        data-name="{{ $row['name'] }}" data-address="{{ $row['url'] }}"
                                                        data-delete-url="{{ route('monitoring.sources.destroy', [$active, $row['id']], false) }}"
                                                    >Видалити</button>
                                                </div>
                                                @if ($active === 'sites' && in_array($row['status']['class'], ['disabled', 'paused'], true))
                                                    <p class="recovery-error" id="recovery-error-{{ $row['id'] }}" role="alert" hidden></p>
                                                @endif
                                                <a class="source-url" href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer">{{ $row['url'] }}</a>
                                                <details
                                                    class="source-details"
                                                    data-posts-url="{{ $postsUrl }}"
                                                    data-month="{{ $selectedMonth }}"
                                                    data-from-day="{{ $selectedFromDay }}"
                                                    data-to-day="{{ $selectedToDay }}"
                                                >
                                                    <summary class="details-toggle">Статус і останні пости</summary>

                                                    <div class="status-panel">
                                                        <div class="status-grid">
                                                            <div class="status-item">
                                                                <span>Статус</span>
                                                                <strong>{{ $row['status']['label'] }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Остання перевірка</span>
                                                                <strong>{{ $row['last_checked_at'] ?? 'Немає даних' }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Наступна перевірка</span>
                                                                <strong>{{ $row['next_check_at'] ?? 'Не заплановано' }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Останній успіх</span>
                                                                <strong>{{ $row['last_success_at'] ?? 'Немає даних' }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Остання помилка</span>
                                                                <strong>{{ $row['last_error_at'] ?? 'Немає даних' }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Збоїв підряд</span>
                                                                <strong>{{ $row['consecutive_failures'] }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Тип помилки</span>
                                                                <strong>{{ $row['last_error_type'] ?? 'Немає' }}</strong>
                                                            </div>
                                                            <div class="status-item">
                                                                <span>Відключено</span>
                                                                <strong>{{ $row['disabled_at'] ?? 'Ні' }}</strong>
                                                            </div>
                                                        </div>

                                                        @if ($row['disabled_reason'] || $row['last_error'])
                                                            <div class="status-error">
                                                                @if ($row['disabled_reason'])
                                                                    <span>Причина відключення</span>
                                                                    <p>{{ $row['disabled_reason'] }}</p>
                                                                @endif

                                                                @if ($row['last_error'])
                                                                    <span>Помилка</span>
                                                                    <p>{{ $row['last_error'] }}</p>
                                                                @endif
                                                            </div>
                                                        @endif

                                                        <div class="posts-block">
                                                            <div class="posts-head">
                                                                <strong>Останні пости зі згадками за {{ $periodLabel }}</strong>
                                                                <span><span class="posts-loaded">{{ count($row['posts']) }}</span> з {{ $row['posts_count'] }}</span>
                                                            </div>

                                                            <div class="post-list" data-loaded="{{ count($row['posts']) }}" data-total="{{ $row['posts_count'] }}">
                                                                @forelse ($row['posts'] as $post)
                                                                    @if ($post['url'])
                                                                        <a class="post-item" href="{{ $post['url'] }}" target="_blank" rel="noopener noreferrer">
                                                                            <span class="post-title">{{ $post['title'] }}</span>
                                                                            <span class="post-date">{{ $post['date'] ?? 'Без дати' }}</span>
                                                                        </a>
                                                                    @else
                                                                        <div class="post-item">
                                                                            <span class="post-title">{{ $post['title'] }}</span>
                                                                            <span class="post-date">{{ $post['date'] ?? 'Без дати' }}</span>
                                                                        </div>
                                                                    @endif
                                                                @empty
                                                                    <div class="post-empty">За {{ $periodLabel }} постів немає.</div>
                                                                @endforelse
                                                            </div>

                                                            @if ($row['posts_has_more'])
                                                                <button class="load-more" type="button" data-offset="{{ $row['posts_next_offset'] }}">Підгрузити ще</button>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </details>
                                            </div>
                                        </td>
                                        <td class="count">{{ number_format($row['mentions_count'], 0, ',', ' ') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="total">
                    <span>Загальна кількість згадок за {{ $periodLabel }}</span>
                    <strong>{{ number_format($totalMentions, 0, ',', ' ') }}</strong>
                </div>
            </section>
        </main>

        @include('monitoring.partials.source-dialogs')

        <script>
            document.addEventListener('click', async (event) => {
                const button = event.target.closest('.recover-site');

                if (! button || button.disabled) {
                    return;
                }

                const errorMessage = button.closest('.source').querySelector('.recovery-error');
                const defaultLabel = button.textContent;
                button.disabled = true;
                button.textContent = 'Перевірка…';
                errorMessage.hidden = true;
                errorMessage.textContent = '';

                try {
                    const response = await fetch(button.dataset.recoverUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                    });

                    if (response.redirected || response.status === 401 || response.status === 419) {
                        throw new Error('Сесію завершено. Оновіть сторінку та увійдіть знову.');
                    }

                    const payload = await response.json();

                    if (! response.ok) {
                        throw new Error(payload.errors?.site?.[0] || 'Не вдалося перевірити сайт. Спробуйте ще раз.');
                    }

                    window.location.reload();
                } catch (error) {
                    errorMessage.textContent = error instanceof SyntaxError || error instanceof TypeError
                        ? 'Не вдалося отримати результат перевірки. Оновіть сторінку та спробуйте ще раз.'
                        : error.message;
                    errorMessage.hidden = false;
                    button.disabled = false;
                    button.textContent = defaultLabel;
                }
            });

            document.addEventListener('click', async (event) => {
                const button = event.target.closest('.load-more');

                if (! button) {
                    return;
                }

                const details = button.closest('.source-details');
                const list = details.querySelector('.post-list');
                const loadedCounter = details.querySelector('.posts-loaded');
                const url = new URL(details.dataset.postsUrl, window.location.origin);

                url.searchParams.set('month', details.dataset.month);

                if (details.dataset.fromDay && details.dataset.toDay) {
                    url.searchParams.set('from_day', details.dataset.fromDay);
                    url.searchParams.set('to_day', details.dataset.toDay);
                }

                url.searchParams.set('offset', button.dataset.offset || '0');

                const defaultLabel = button.textContent;
                button.disabled = true;
                button.textContent = 'Завантаження...';

                try {
                    const response = await fetch(url.toString(), {
                        headers: {
                            'Accept': 'application/json',
                        },
                    });

                    if (! response.ok) {
                        throw new Error('Request failed');
                    }

                    const payload = await response.json();
                    list.querySelector('.post-empty')?.remove();

                    payload.items.forEach((post) => {
                        list.appendChild(createPostElement(post));
                    });

                    list.dataset.loaded = String(Number(list.dataset.loaded || 0) + payload.items.length);
                    loadedCounter.textContent = list.dataset.loaded;
                    button.dataset.offset = payload.next_offset;

                    if (! payload.has_more) {
                        button.remove();
                        return;
                    }

                    button.disabled = false;
                    button.textContent = defaultLabel;
                } catch (error) {
                    button.textContent = 'Не вдалося завантажити';

                    setTimeout(() => {
                        button.disabled = false;
                        button.textContent = defaultLabel;
                    }, 1800);
                }
            });

            function createPostElement(post) {
                const element = post.url ? document.createElement('a') : document.createElement('div');
                const title = document.createElement('span');
                const date = document.createElement('span');

                element.className = 'post-item';

                if (post.url) {
                    element.href = post.url;
                    element.target = '_blank';
                    element.rel = 'noopener noreferrer';
                }

                title.className = 'post-title';
                title.textContent = post.title || 'Без назви';

                date.className = 'post-date';
                date.textContent = post.date || 'Без дати';

                element.append(title, date);

                return element;
            }
        </script>
    </body>
</html>
