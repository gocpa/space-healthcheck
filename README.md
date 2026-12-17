# gocpa/space-healthcheck

[![Latest Version on Packagist](https://img.shields.io/packagist/v/gocpa/space-healthcheck.svg?style=flat-square)](https://packagist.org/packages/gocpa/space-healthcheck)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/gocpa/space-healthcheck/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/gocpa/space-healthcheck/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/gocpa/space-healthcheck.svg?style=flat-square)](https://packagist.org/packages/gocpa/space-healthcheck)

Пакет для мониторинга проектов GoCPA: отдаёт порталу состояние стенда (`GET /space/check`) и сообщает
ему о деплоях (`php artisan gocpaspace:send-environment`).

## Документация

Здесь описан сам пакет. Как подключить мониторинг к проекту целиком — в базе знаний
(нужен доступ к порталу):

- [Мониторинг здоровья Laravel-проектов GoCPA](https://gocpa.space/faq/developers/items/283) —
  установка, набор проверок, планировщик, уведомления, чеклист;
- [Собственные health-проверки проекта](https://gocpa.space/faq/developers/items/282) —
  что проверять сверх базового набора и как не нагрузить проект.

Проверки выполняет [spatie/laravel-health](https://spatie.be/docs/laravel-health), изменения по версиям —
в [CHANGELOG](CHANGELOG.md).

## Установка

```shell
composer require gocpa/space-healthcheck
```

После установки добавьте конфигурацию в файл .env

```ini
# Токен для интеграции с gocpa.space
GOCPASPACE_HEALTHCHECK_SECRET=example_secret

# Идентификатор проекта на gocpa.space
GOCPASPACE_HEALTHCHECK_PROJECT_ID=123

# Папка с проектом на сервере
GOCPASPACE_HEALTHCHECK_FOLDER=/var/www/projectfolder

# Если проект в докере - укажите тут внешний порт
WEBSERVER_EXT_PORT=8081
# или APP_PORT=8081

# Необязательно: адрес вебхука, например для проверки на локальном портале
GOCPASPACE_HEALTHCHECK_WEBHOOK_URL=https://gocpa.space/api/webhooks/project/environments/update
```

Всё ли подключено, проверит команда:

```shell
php artisan gocpaspace:doctor            # --offline — без обращения к gocpa.space
```

Она смотрит секрет, коммит, зарегистрированные проверки, команды в планировщике, свежесть результатов
и принимает ли портал секрет. Деплой при этом не записывается. При неполадках код выхода — `1`.

## Стенд без `.git/`

В docker-образе каталога `.git/` обычно нет. Тогда полный хеш коммита берётся из переменных
`GOCPASPACE_HEALTHCHECK_GIT_COMMIT`, `GOCPASPACE_HEALTHCHECK_GIT_BRANCH`, `GOCPASPACE_HEALTHCHECK_GIT_TAG`
либо из файла `REVISION` в корне проекта:

```dockerfile
ARG GIT_COMMIT
RUN echo "$GIT_COMMIT" > REVISION
```

# Базовые проверки и Telegram

Нужен установленный `spatie/laravel-health`.

```php
use GoCPA\SpaceHealthcheck\Health\BaseChecks;
use Spatie\Health\Facades\Health;

Health::checks([
    ...BaseChecks::make(maxConnections: 80, maxDatabaseGb: 30, maxRedisMb: 1000),
    // свои проверки проекта
]);
```

Состав зависит от проекта: Redis, Horizon и очереди проверяются, только если используются, список очередей
берётся из `config/horizon.php`. `EnvironmentCheck` добавляется, если задано ожидаемое окружение стенда:
`GOCPASPACE_HEALTHCHECK_EXPECTED_ENV=staging`.

Уведомления в Telegram подключаются в `config/health.php`, сторонний пакет не нужен:

```php
'notifications' => [
    GoCPA\SpaceHealthcheck\Health\TelegramNotification::class => [
        GoCPA\SpaceHealthcheck\Health\TelegramChannel::class,
    ],
],
'only_on_failure' => true,
```

```ini
TELEGRAM_BOT_TOKEN=
TELEGRAM_HEALTH_CHAT_ID=
TELEGRAM_API_BASE_URI=https://api.telegram.org
```

Сбой отправки попадает в лог проекта и не мешает сохранить результаты проверок.

# Ответ `/space/check`

| Ключ | Что в нём |
|---|---|
| `git`, `composer` | Развёрнутый коммит и версии ключевых пакетов |
| `health` | Последние результаты laravel-health |
| `healthStatus` | Свежесть этих результатов: `ok`, `stale` (старше `GOCPASPACE_HEALTHCHECK_STALE_MINUTES`, по умолчанию 5 минут) или `unavailable`. Сами проверки при `ok` могут быть красными |
| `runtime` | Версии PHP и Laravel, режим обслуживания, кэш конфига, число невыполненных миграций |
| `audit` | Итог `gocpaspace:audit`: когда проверяли, число уязвимостей по уровням и список уязвимых пакетов. `null` — ещё не проверяли |
| `exception` | Текст ошибки, если часть данных собрать не удалось |

Во время `artisan down` эндпоинт отвечает `200` с `runtime.maintenance: true`.

# Аудит пакетов

`php artisan gocpaspace:audit` сверяет установленные пакеты, кроме dev, с базой уязвимостей Packagist — как
`composer audit --no-dev`, но без самого composer. Итог попадает в ключ `audit` ответа `/space/check`.

В планировщик команду добавлять не нужно, пакет делает это сам. Проверка идёт раз в сутки, а также после
обновления пакетов или очистки кэша. `gocpaspace:send-environment` обновляет итог сам, когда сообщает о
завершённом деплое: `optimize:clear` стирает его вместе с кэшем. Поэтому вызывайте её после очистки кэша. Стенду нужен доступ к `packagist.org`; наружу уходят только имена
пакетов, без `gocpa/*`. Отключить: `GOCPASPACE_HEALTHCHECK_AUDIT=false`.

# CI/CD

Команда `php artisan gocpaspace:send-environment` отправляет в gocpa.space снимок стенда: конфигурацию,
текущий коммит (`git`), этап деплоя (`deploy`) и миграции последнего batch (`migrations`). По этим
вебхукам портал строит историю деплоев и список PR, попавших на стенд.

Без опций команда сообщает о завершённом деплое — её достаточно вызвать последним шагом.

| Опция | Значение |
|---|---|
| `--event=started\|finished\|failed` | Этап деплоя, по умолчанию `finished`. Другое значение — ошибка, ничего не отправляется |
| `--deploy-id=` | Идентификатор запуска, общий для `started`/`finished`/`failed` одного деплоя |
| `--by=` | Кто запустил деплой: логин из CI или `ansible_user_id`. Не задан — `null` |
| `--message=` | Пояснение к этапу, обычно текст ошибки при `failed`; обрезается до 2000 символов |

Тело при любом этапе полное: при `started` в `git` ещё лежит предыдущий коммит.

## Надёжность отправки

- При обрыве соединения, ответах 5xx и 429 запрос повторяется: всего 3 попытки с паузой 2 с.
  Остальные 4xx не повторяются — 404 означает неверный `GOCPASPACE_HEALTHCHECK_SECRET`.
- Если отправить так и не удалось, команда завершается с кодом `1`. Ронять ли из-за этого деплой,
  решает сам деплой: в ansible — `ignore_errors: true` или `failed_when`.

## Пример для ansible

```yaml
- name: Деплой
  vars:
    deploy_id: "{{ ansible_date_time.iso8601 }}"
    deploy_by: "{{ lookup('env', 'GITHUB_ACTOR') | default(ansible_user_id, true) }}"
    space_cmd: >-
      php artisan gocpaspace:send-environment
      --deploy-id={{ deploy_id | quote }} --by={{ deploy_by | quote }}
  block:
    - name: Сообщить gocpa.space о начале деплоя
      ansible.builtin.command: "{{ space_cmd }} --event=started"
      args:
        chdir: "{{ project_path }}"
      ignore_errors: true

    # ... шаги деплоя ...

    - name: Сообщить gocpa.space о завершении деплоя
      ansible.builtin.command: "{{ space_cmd }} --event=finished"
      args:
        chdir: "{{ project_path }}"
      ignore_errors: true
  rescue:
    - name: Сообщить gocpa.space о сбое деплоя
      ansible.builtin.command: >-
        {{ space_cmd }} --event=failed
        --message={{ (ansible_failed_result.msg | default('') ~ ' ' ~ ansible_failed_result.stderr | default('')) | trim | quote }}
      args:
        chdir: "{{ project_path }}"
      ignore_errors: true

    - name: Завершить плейбук с ошибкой
      ansible.builtin.fail:
        msg: "Деплой не удался: {{ ansible_failed_task.name }}"
```

`deploy_id` берётся из фактов, собранных при старте плейбука, поэтому все три вызова получают одно значение.

# Проверка

```shell
source .env
curl "${APP_URL}/space/check" --header "accept: application/json" --header "x-space-secret-key: ${GOCPASPACE_HEALTHCHECK_SECRET}"
php artisan gocpaspace:send-environment
```
