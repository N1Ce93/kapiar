# Как подключить Instagram

Instagram читается через официальный Meta Business Discovery API. Ищем общие ключевые слова **только в подписях постов и Reels**, без Stories, комментариев, распознавания картинок, скачивания видео и речи.

Источники должны быть доступными Business/Creator-аккаунтами. Обычный личный аккаунт, даже публичный, не подходит. Авторизация владельцев источников не требуется.

## 1. Настроить Meta

Эта интеграция использует **Instagram API with Facebook Login**, а не Instagram Login с `instagram_business_*` permissions. Для этого варианта:

1. Ваш собственный профессиональный Instagram-аккаунт должен быть связан с Facebook Page.
2. Создайте и настройте совместимое приложение в Meta for Developers с Facebook Login и доступом к Instagram API.
3. Добавьте точный HTTPS callback URL:
   `https://ваш-домен/instagram/oauth/callback`.
4. Facebook-пользователь, проходящий OAuth, должен иметь необходимые права на связанную Page и Instagram.
5. Запросите разрешения `instagram_basic`, `instagram_manage_insights`, `pages_read_engagement`, `pages_show_list`, `business_management`. Последнее нужно для поиска Pages, принадлежащих бизнес-портфолио: одного `pages_show_list` может быть недостаточно. Если роль на Page выдана через Business Manager, Meta может дополнительно требовать `ads_read` или `ads_management` для Business Discovery; добавьте подходящее разрешение в `INSTAGRAM_SCOPES`. Доступность разрешений, режим приложения, App Review и Business Verification зависят от конфигурации приложения и требований Meta. Наличие Business-аккаунта не заменяет эти настройки.

Если текущий Meta App Dashboard предлагает только другой тип интеграции, не подставляйте токен Instagram Login: этот клиент рассчитан на Facebook User token и Business Discovery. Сначала проверьте поддержку этого сценария в вашем Meta-приложении.

Документация:
- https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/business_discovery/
- https://developers.facebook.com/docs/graph-api/overview/rate-limiting/
- https://developers.facebook.com/docs/graph-api/changelog/non-versioned-changes/nvc-2023#september-15--2023

В `src/.env`:

```env
INSTAGRAM_MONITORING_ENABLED=false
INSTAGRAM_CLIENT_ID=meta_app_id
INSTAGRAM_CLIENT_SECRET=meta_app_secret
INSTAGRAM_REDIRECT_URI=https://ваш-домен/instagram/oauth/callback
INSTAGRAM_USER_ID=
INSTAGRAM_GRAPH_VERSION=v25.0
INSTAGRAM_SCOPES=instagram_basic,instagram_manage_insights,pages_read_engagement,pages_show_list,business_management
INSTAGRAM_REQUESTS_PER_HOUR=180
```

Версия Graph API настраивается отдельно; выбирайте поддерживаемую вашим приложением версию. `INSTAGRAM_CLIENT_ID` и secret — реквизиты Meta-приложения, не логин/пароль Instagram. Не коммитьте их.

## 2. Применить миграции и авторизоваться

Из корня проекта:

```bash
docker compose run --rm marketing-php php artisan migrate --force
docker compose run --rm marketing-php php artisan config:clear
```

Если при деплое используете `config:cache`, пересоберите кеш после изменения `.env`.

Откройте `/instagram` под существующим входом мониторинга и нажмите **«Підключити Instagram»**. Начало OAuth — POST с CSRF-защитой; callback проверяет одноразовый `state`, ограниченный десятью минутами.

Сначала приложение ищет Instagram через `/me/accounts`. Если связанных Instagram-аккаунтов там нет, оно получает доступные бизнес-портфолио через `/me/businesses` и проверяет `/{business-id}/owned_pages`. Все списки обходятся с пагинацией; Instagram-аккаунты с одинаковым ID объединяются. URL из `paging.next` напрямую не запрашивается — используются курсоры и фиксированный API host. При ошибке прав или неполном обходе подключение не сохраняется: частичный список не выдаётся за полный.

Если настройки уже существовали, добавьте `business_management` в вашу строку `INSTAGRAM_SCOPES`: изменение значения по умолчанию в коде не заменяет явно заданное значение `.env`. Очистите/пересоберите кеш конфигурации, перезапустите PHP и Instagram worker/scheduler, затем повторите OAuth. Авторизация повторно запрашивает ранее отклонённые разрешения; выбор разрешения ещё не означает его выдачу. Проверить фактический доступ можно GET-запросом `me/permissions` в Graph API Explorer: нужные разрешения должны иметь статус `granted`.

Если через Facebook доступны несколько Instagram-аккаунтов, приложение покажет их username и ID. Задайте нужный `INSTAGRAM_USER_ID`, обновите конфигурацию и пройдите OAuth снова.

Долгоживущий Facebook User token хранится в БД **зашифрованным APP_KEY**, не выводится на странице или в CLI. Сохраните APP_KEY при деплое. Срок действия показан на странице; перед истечением или после отзыва доступа требуется повторный OAuth. Автоматического бессрочного обновления Facebook User token здесь нет.

## 3. Добавить источники

```bash
docker compose run --rm marketing-php php artisan instagram-accounts:add "https://www.instagram.com/inform.zp"
docker compose run --rm marketing-php php artisan instagram-accounts:add "@tvmtmonline" --title="МТМ"
```

Добавление сначала проверяет профиль через API. При недоступности профиля команда возвращает ошибку, а новый источник не сохраняется. Если сбой произошёл уже во время первичной загрузки, сохранённый источник останется неинициализированным: его следующая успешная проверка также пройдёт без старых уведомлений.

По умолчанию при добавлении сохраняются до 100 последних публикаций; можно задать `--backfill-limit=500` (1–1000). Старые подписи анализируются для статистики, но **никогда не отправляются в Telegram**. Повторное добавление уже инициализированного источника не сбрасывает checkpoint и не включает отключённый источник.

Два начальных профиля можно добавить без обращения к API отдельным seeder:

```bash
docker compose run --rm marketing-php php artisan db:seed --class=InstagramAccountsSeeder --force
```

Он также включён в общий DatabaseSeeder. Seeded-профили ещё не проверены через Meta: первый успешный опрос проверит доступность и инициализирует их без уведомлений. Seeder не включает ранее отключённые источники.

## 4. Включить мониторинг

После OAuth и проверки источников:

```env
INSTAGRAM_MONITORING_ENABLED=true
```

Обновите кеш конфигурации, если он используется, затем:

```bash
docker compose up -d --build marketing-instagram-queue
docker compose restart marketing-scheduler
```

Нужны асинхронная очередь (`QUEUE_CONNECTION=redis`), общий cache store с блокировками и существующие настройки Telegram для уведомлений.

Scheduler каждую минуту выбирает только наступившие источники. **Один исправный источник проверяется раз в 30 минут после успешной проверки**; задачи распределяются с шагом 20 секунд. При росте очереди, ошибках и ограничениях интервал может быть больше.

Каждая страница API, CLI-запрос и OAuth-запрос учитываются в общей локальной квоте: по умолчанию 180 запросов/час. Например, 40 источников с двумя запросами на проверку потребуют около 160 запросов/час; дополнительные страницы и повторы увеличивают расход. Это локальный бюджет приложения, **не обещание квоты Meta**. Заголовки загрузки Meta, HTTP 429 и ошибки квоты вызывают общую паузу. За плату запросы автоматически не покупаются.

При ошибке токена или общих прав приостанавливается подключение Instagram с одним уведомлением в Telegram; источники не отключаются по одному. Переподключитесь на `/instagram`. Ошибки отдельного источника используют существующий backoff: 30 минут, 2 часа, 4 часа, затем 6 часов. Неоднозначные ошибки доступности профиля не считаются подтверждением его окончательного удаления.

## 5. Управление и ручная проверка

```bash
docker compose run --rm marketing-php php artisan instagram-accounts:manage list
docker compose run --rm marketing-php php artisan instagram-accounts:check "@inform.zp"
docker compose run --rm marketing-php php artisan instagram-accounts:manage disable "@inform.zp"
docker compose run --rm marketing-php php artisan instagram-accounts:manage enable "@inform.zp"
docker compose run --rm -it marketing-php php artisan instagram-accounts:manage delete "@inform.zp"
```

Ручная проверка синхронная, не требует worker, учитывает квоту и может отправлять новые совпадения. Она доступна и при `INSTAGRAM_MONITORING_ENABLED=false` для первоначального тестирования. `enable` источника не восстанавливает OAuth.

Удаление требует подтверждения (`--force` для осознанного неинтерактивного удаления) и удаляет публикации и совпадения этого источника. ID источника также можно передать вместо username; для полностью цифрового username используйте `@username`.

Страница `/instagram` показывает подключение, срок токена, общую паузу API, состояние источников и уникальные публикации со совпадениями за выбранный месяц/дни. Просмотр страницы не обращается к Meta. Статус подключения/источника не гарантирует работоспособность worker. Публикации учитываются по дате Instagram, время — в часовом поясе приложения (по умолчанию Киев).

Пагинация использует курсоры Business Discovery, даже если API не возвращает `next`. Checkpoint меняется только после успешного полного сбора и обработки. Защита ограничивает один опрос 1000 публикациями; при превышении или повторении курсора проверка завершится ошибкой без продвижения checkpoint. Подтверждённые Telegram-отправки повторно не отправляются; неуспешные повторяются. Абсолютная exactly-once доставка невозможна: если Telegram принял сообщение, но соединение оборвалось до подтверждения либо процесс завершился до записи `notified_at`, повтор возможен.

### Instagram в ежемесячном отчёте

Общий XLSX-отчёт `reports:send-monthly` содержит три листа: `Sites`, `Telegram`, `Instagram`. Лист Instagram группирует публикации со совпадениями по аккаунтам и показывает количество уникальных постов/Reels, дату Instagram, текст подписи, ссылку на конкретную публикацию и найденные ключевые слова. Несколько совпавших ключей не увеличивают количество публикаций; одинаковые фразы в списке ключей объединяются.

Учитывается период от начала выбранного месяца включительно до начала следующего исключительно, в часовом поясе приложения (по умолчанию Киев). Аккаунты без совпадений за этот период не включаются. Исторические совпадения остаются в отчёте даже при отключении аккаунта или ключа. Первичная загрузка и публикации без отправленного Telegram-уведомления тоже учитываются — как в веб-статистике. При отсутствии упоминаний лист Instagram всё равно создаётся с `Total = 0`.

Отчёт строится только по сохранённым данным БД, без запросов к Meta. Автоматическая отправка остаётся по существующему расписанию: первого числа в 08:00 по Киеву за предыдущий месяц. Команда с `--month=YYYY-MM` формирует и **реально отправляет** отчёт за указанный месяц в настроенный Telegram-чат.

Instagram пока не включён в MySQL event очистки данных сайтов/Telegram. Его публикации сохраняются до удаления источника; если нужна отдельная политика хранения, настройте её до длительной эксплуатации.

## 6. Деплой обновлений

Останавливайте scheduler и Instagram worker до миграций, затем обновляйте код/конфигурацию:

```bash
docker compose stop marketing-scheduler marketing-instagram-queue
docker compose run --rm marketing-php php artisan migrate --force
docker compose up -d --build marketing-instagram-queue marketing-scheduler
```

Это дополнение к общему runbook в README; остальные workers обслуживаются по существующей процедуре.
