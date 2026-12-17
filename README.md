# News Monitor

Laravel-приложение мониторит новостные сайты, публичные Telegram-каналы, подписи постов/Reels Instagram Business/Creator и новые непрочитанные Gmail-письма. Найденные совпадения проверяются по ключевым словам и отправляются в Telegram.

## Требования

- Docker
- Docker Compose

## Первый Запуск

Создать корневой `.env` для Docker Compose:

```bash
cp .env.example .env
```

Задайте сильный пароль до первого запуска MySQL:

```env
MYSQL_DATABASE=marketing
MYSQL_ROOT_PASSWORD=change_this_password
```

Создать Laravel `.env`:

```bash
cp src/.env.example src/.env
```

В `src/.env` пароль БД должен совпадать с `MYSQL_ROOT_PASSWORD`:

```env
APP_ENV=production
APP_DEBUG=false
DB_DATABASE=marketing
DB_USERNAME=root
DB_PASSWORD=change_this_password
QUEUE_CONNECTION=redis
CACHE_STORE=redis
```

Установить зависимости:

```bash
docker compose run --rm marketing-php composer install --no-cache --no-dev --optimize-autoloader
```

Сгенерировать ключ приложения:

```bash
docker compose run --rm marketing-php php artisan key:generate
```

Поднять базовые сервисы:

```bash
docker compose up -d marketing-db marketing-cache
```

Применить миграции:

```bash
docker compose run --rm marketing-php php artisan migrate --force
```

Добавить стартовые сайты, Telegram-каналы и ключевые слова:

```bash
docker compose run --rm marketing-php php artisan db:seed --force
```

По умолчанию seeder не делает live-probe внешних сайтов. Если нужно переопределить источники по live-detection, задайте `MONITORED_SITES_PROBE_ON_SEED=true` вручную и используйте это только осознанно.

Собрать старые статьи без Telegram-уведомлений:

```bash
docker compose run --rm marketing-php php artisan parser:backfill --limit=500
```

## Запуск Мониторинга

Scheduler каждые 10 минут ставит в очередь только источники, у которых наступил `next_check_at`. Исправные сайты проверяются раз в 30 минут, Telegram-каналы — раз в 10 минут:

```bash
docker compose up -d marketing-scheduler
```

После первой ошибки проверка повторяется через 30 минут, после второй — через 2 часа, после третьей источник приостанавливается на 4 часа. После четвёртой и последующих временных ошибок проверка повторяется каждые 6 часов; окончательное отключение возможно при подтверждении постоянной ошибки на четвёртой проверке.

Worker сайтов обрабатывает очередь `sources`:

```bash
docker compose up -d marketing-sources-queue
```

Telegram worker обрабатывает очередь `telegram`. Запускайте его только после успешного `telegram:status`:

```bash
docker compose up -d marketing-telegram-queue
```

Если Telegram session/MadelineProto нестабилен, оставьте `marketing-telegram-queue` выключенным. Мониторинг сайтов продолжит работать отдельно.

Gmail worker обрабатывает очередь `email`. Запускайте его только после OAuth-настройки и первой инициализации через `gmail:check`:

```bash
docker compose up -d marketing-email-queue
```

## Управление источниками через сайт

После входа откройте `/sites`, `/telegram` или `/instagram` и нажмите **«Додати сайт»**, **«Додати канал»** или **«Додати акаунт»**. Введите адрес сайта, ссылку на публичный Telegram-канал или профиль Instagram Business/Creator. Для Telegram и Instagram можно указать `@username`. Название необязательно.

На `/sites` доступны два режима:

- **«Автоматично»** — введите адрес и нажмите **«Перевірити сайт»**. До подтверждения сайт и статьи в БД не сохраняются. Форма покажет выбранный RSS/HTML, адрес источника, количество найденных статей в ленте или на первой странице, до пяти ссылок и фрагмент первой статьи. Исправленные параметры можно проверить кнопкой **«Перевірити повторно»**.
- **«Вручну»** — укажите адрес сайта, название и тип источника. Для RSS укажите `feed_url`, для HTML — `listing_url` и при необходимости `article_url_pattern`. Для обоих типов можно указать CSS-селектор `content_selector`. Проверка на сайте необязательна. [Примеры настроек](doc/add-site.md).

**«Додати сайт»** сохраняет выбранные параметры без повторного автоопределения. Мониторинг включается после загрузки истории. Если загрузка не удалась, настройки сохраняются, а сайт остаётся выключенным. После устранения проблемы нажмите **«Перевірити та увімкнути»**.

Проверка и первая загрузка выполняются в очередях `sources`, `telegram` и `instagram`. Нужны работающий обработчик соответствующей очереди и общий кеш для веб-приложения и обработчиков (в Docker — Redis). После обновления кода перезапустите используемые обработчики. Результат отображается на странице. Если за 20 минут обработка не началась, заявка истекает. Старые публикации загружаются без уведомлений. Повторное добавление не меняет настройки существующего источника.

**«Видалити»** после подтверждения удаляет из базы мониторинга источник, его публикации и совпадения **за все периоды**, независимо от выбранного фильтра. При повторном формировании отчётов эти данные уже не учитываются. Если источник ожидает проверки или проверяется, повторите удаление после её завершения.

## Telegram

Для уведомлений и чтения каналов заполните в `src/.env`:

```env
TELEGRAM_BOT_TOKEN=
TELEGRAM_CHAT_ID=
TELEGRAM_REVIEW_THREAD_ID=
TELEGRAM_REPLY_TO_CHAT_ID=-1002354975882
TELEGRAM_REPLY_TO_MESSAGE_ID=8240
TELEGRAM_API_ID=
TELEGRAM_API_HASH=
TELEGRAM_SESSION=storage/app/telegram/client.session
TELEGRAM_MONITORING_ENABLED=false
```

Перед интерактивным login остановите Telegram worker:

```bash
docker compose stop marketing-telegram-queue
docker compose run --rm -it marketing-php php artisan telegram:login
docker compose run --rm marketing-php php artisan telegram:status
```

После успешного статуса установите `TELEGRAM_MONITORING_ENABLED=true`, перезапустите scheduler и запустите worker:

```bash
docker compose restart marketing-scheduler
docker compose up -d marketing-telegram-queue
```

## Instagram

Источники добавляются на странице `/instagram` или через `instagram-accounts:add` по ссылке или `@username`. Проверяются подписи постов и Reels раз в 30 минут с учётом лимитов Meta. Первичная загрузка не отправляет старые публикации. Раздел `/instagram` показывает подключение, источники и совпадения.

Нужно настроить Meta OAuth (Facebook Login + Business Discovery), подключить свой профессиональный Instagram-аккаунт, связанный с Facebook Page, и запустить отдельный worker `marketing-instagram-queue`. По умолчанию `INSTAGRAM_MONITORING_ENABLED=false`. Добавляемые источники тоже должны быть доступными Business/Creator-аккаунтами — одной публичности недостаточно.

Полная настройка, команды и ограничения: [Как подключить Instagram](doc/add-instagram.md).

## Gmail

Gmail проверяется в `08:00`, `10:00`, `12:00`, `14:00` и `16:00` по Киеву через History API. Обрабатываются только новые письма с метками `INBOX` и `UNREAD`; спам, архив, отправленные письма, черновики и корзина пропускаются. После совпадения ключа в теме текст отзыва извлекается из тела письма и отправляется в тему `TELEGRAM_REVIEW_THREAD_ID` чата `TELEGRAM_CHAT_ID` со ссылкой на Gmail. Если ID темы не задан, сообщение отправляется по общим правилам Telegram-уведомлений. Затем письмо получает ярлыки совпавших ключей и отмечается прочитанным.

Заполните в `src/.env` OAuth-параметры с правом `gmail.modify`:

```env
GMAIL_MONITORING_ENABLED=false
GMAIL_CLIENT_ID=
GMAIL_CLIENT_SECRET=
GMAIL_REFRESH_TOKEN=
```

Проверьте OAuth, инициализируйте checkpoint без обработки старых писем и добавьте первый ключ с интерактивным выбором ярлыка:

```bash
docker compose run --rm marketing-php php artisan gmail:status
docker compose run --rm marketing-php php artisan gmail:check
docker compose run --rm -it marketing-php php artisan email-keywords:add "Оставить свой отзыв"
```

После этого установите `GMAIL_MONITORING_ENABLED=true`, перезапустите scheduler и запустите worker:

```bash
docker compose restart marketing-scheduler
docker compose up -d marketing-email-queue
```

Успешно обработанные письма в базе не сохраняются. Временная запись содержит только Gmail message ID, совпавшие ключи, целевые ярлыки и этап обработки; тема и тело письма в БД не записываются. Запись удаляется после изменения письма в Gmail. Подробная настройка: [Как подключить Gmail](doc/add-gmail.md).

При окончательной ошибке мониторинг ставится на паузу и один раз отправляет причину в Telegram. Для ручной проверки и безопасного возобновления выполните:

```bash
docker compose exec marketing-php php artisan gmail:resume
```

Команда сразу проверяет Gmail и обрабатывает новые письма: отправляет совпадения по активным ключам в Telegram, добавляет ярлыки и отмечает письма прочитанными. Только после успешной обработки снимается пауза. При ошибке причина выводится в консоль, команда возвращает ненулевой код, мониторинг остаётся на паузе. Команду можно запускать и без паузы для внеплановой проверки; в конце выводятся счётчики найденных писем и отправленных уведомлений.

Требуется `GMAIL_MONITORING_ENABLED=true`; команда не изменяет `.env`. Первый запуск без checkpoint только инициализирует мониторинг, не рассылая старые письма. Проверка выполняется синхронно, без email worker; для последующих автоматических проверок должны работать scheduler и email worker.

### Gmail В Веб-Интерфейсе

На страницах `/sites` и `/telegram` ссылка **Gmail** открывает отдельную страницу `/gmail`: аккаунт, последняя проверка, пауза, ошибка, количество ожидающих писем и результат последнего восстановления. Страница сразу получает актуальные данные из БД и блокировки текущей проверки, без кеширования ответа. Затем состояние обновляется каждые 3 секунды, пока вкладка видима; также доступна кнопка **«Оновити стан»**. При возвращении во вкладку данные запрашиваются заново. Если обновление не удалось, страница предупреждает, что данные могли устареть. Просмотр состояния не обращается к Google. Время отображается по Киеву. «Активен» означает, что мониторинг включён и не на паузе, но не подтверждает доступность Google или работоспособность worker.

Для приостановленного или ещё не инициализированного парсера доступна кнопка **«Перевірити та відновити»** (при первом запуске — **«Перевірити та ініціалізувати»**). Она запускает проверку в очереди `email`, отправляет новые совпадения в Telegram и снимает паузу только после успеха. Результат и ошибки сохраняются в БД и видны после повторного открытия страницы; переход на другую страницу не отменяет фоновую проверку. Повторный запуск во время ожидания или обработки заблокирован; зависший запрос без работающей проверки истекает через 20 минут, после чего можно повторить попытку. Старые задачи не перезаписывают результат нового запроса.

Перед использованием примените миграции и обновите email worker:

```bash
docker compose exec marketing-php php artisan migrate --force
docker compose restart marketing-email-queue
```

Если worker ещё не запущен, используйте `docker compose up -d marketing-email-queue`. Нужны `GMAIL_MONITORING_ENABLED=true`, асинхронная очередь (в production — `QUEUE_CONNECTION=redis`) и общий cache store с поддержкой блокировок. Настройки `.env` через страницу не изменяются. Доступ защищён тем же входом, что и страницы мониторинга; запуск — POST-запросом с CSRF-защитой. CLI-команда `gmail:resume` остаётся синхронной и использует ту же логику проверки и возобновления.

## Release / Deploy Runbook

Перед деплоем остановите scheduler и workers, обновите основной контейнер и примените миграции до запуска нового кода:

```bash
docker compose stop marketing-scheduler marketing-sources-queue marketing-telegram-queue marketing-email-queue marketing-instagram-queue
docker compose up -d --build marketing-php
docker compose exec marketing-php php artisan migrate --force
docker compose up -d --build marketing-php marketing-scheduler marketing-sources-queue marketing-email-queue
```

Telegram worker включайте отдельно, только если `telegram:status` успешен:

```bash
docker compose run --rm marketing-php php artisan telegram:status
docker compose up -d --build marketing-telegram-queue
```

Если Telegram session/MadelineProto нестабилен, оставьте `TELEGRAM_MONITORING_ENABLED=false`, очистите очередь `telegram` от stale jobs и держите `marketing-telegram-queue` выключенным до восстановления `telegram:status`.

Если Instagram настроен и включён, после миграций также обновите его worker:

```bash
docker compose up -d --build marketing-instagram-queue
```

Проверить расписание:

```bash
docker compose run --rm marketing-php php artisan schedule:list
```

Проверить очереди:

```bash
docker compose run --rm marketing-php php artisan queue:monitor redis:sources --max=200
docker compose run --rm marketing-php php artisan queue:monitor redis:telegram --max=200
```

Если scheduler был аварийно остановлен, очистите stale mutexes:

```bash
docker compose run --rm marketing-php php artisan schedule:clear-cache
```

## Ежемесячный Отчёт

Первого числа в 08:00 по Киеву scheduler формирует XLSX за предыдущий месяц и отправляет его в настроенный Telegram-чат. Файл содержит листы **Sites**, **Telegram** и **Instagram**: источники, количество уникальных публикаций со совпадениями, даты, заголовки/подписи, URL и ключевые слова. На каждом листе есть итог `Total`; при отсутствии данных — `0`.

Для Instagram несколько ключей в одном посте/Reels считаются одной публикацией. Используется дата публикации Instagram, включая совпадения из первичной загрузки и ещё не отправленные в Telegram; данные берутся из БД без обращения к Meta.

Ручная команда ниже **реально отправляет файл в Telegram**:

```bash
docker compose exec marketing-php php artisan reports:send-monthly --month=2026-12
```

Без `--month` используется предыдущий месяц.

## Полезные Команды

```bash
docker compose ps
docker compose logs -f marketing-scheduler
docker compose logs -f marketing-sources-queue
docker compose logs -f marketing-telegram-queue
docker compose logs -f marketing-email-queue
docker compose run --rm marketing-php php artisan sites:probe "https://example.com/"
docker compose run --rm marketing-php php artisan sites:add "https://example.com/"
docker compose run --rm marketing-php php artisan parser:check --site="example.com" --limit=5 --no-notify
```

## Новости НСЗУ

Для HTML-источника с адресом `https://nszu.gov.ua/news` (также поддерживается `www`) парсер автоматически использует JSON API сайта: `/api/news?page=N` для списка и `/api/news/<slug>` для текста статьи. Существующая запись источника подходит без миграций и изменения настроек. В базе и уведомлениях сохраняются обычные ссылки `/news/<slug>`.

Клиент запрашивает украинскую локализацию, учитывает пагинацию API (сейчас по 6 новостей) и извлекает текст из JSON-дерева `data.news.content`. Ошибки HTTP, неверный JSON и пустой текст учитываются как ошибки проверки источника; 403 не вызывает немедленных повторов. API также защищено Cloudflare, поэтому оно не гарантирует отсутствие блокировок.

Локальная проверка без обращения к внешним сервисам:

```bash
docker compose run --rm --no-deps marketing-php php artisan test --filter=Nszu
```

## Документация

- [Как добавить сайт](doc/add-site.md)
- [Как добавить Telegram-канал](doc/add-telegram.md)
- [Как подключить Gmail](doc/add-gmail.md)
- [Как подключить Instagram](doc/add-instagram.md)
