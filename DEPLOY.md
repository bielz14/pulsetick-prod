# PulseTick: развёртывание в продакшн

Два варианта на одних и тех же образах:

| Вариант | Файлы | Для чего |
|---|---|---|
| **Разные серверы** | `deploy/<роль>/docker-compose.yml` + `deploy/<роль>/.env` | рабочая нагрузка, масштабирование по ролям |
| Один сервер | `docker-compose.yml` + `.env` | небольшая установка, стенд |

## Чем отличается от dev

| | dev (`pulsetick`) | prod (этот каталог) |
|---|---|---|
| Код | смонтирован с диска, hot reload | встроен в образы |
| core-symfony | `php -S`, `APP_ENV=dev` | PHP-FPM, `APP_ENV=prod`, OPcache + preload, без dev-зависимостей и тестов |
| Node-сервисы | `tsx watch` | скомпилированный JS (Node 22), только prod-зависимости, пользователь `node` |
| frontend | Vite dev-сервер | статическая сборка в образе `gateway` (nginx), без source maps |
| Секреты | значения по умолчанию | обязательны: без них compose не стартует |
| PostgreSQL / Redis / RabbitMQ | порты открыты | только на внутреннем IP (`BIND_IP`) или вообще не публикуются; у Redis пароль |
| Ошибки `/api/*` | HTML-страница Symfony | JSON `{"error": "...", "message": "..."}` |
| Защита входа | счётчик в кэше контейнера | счётчик в PostgreSQL (`cache_items`), общий для всех серверов core |

## Роли и серверы

```
                      интернет (HTTPS-балансировщик / прокси)
                                    │ :80
                          ┌─────────▼─────────┐
                          │  gateway (1..N)   │ nginx + React
                          └──┬──────┬──────┬──┘
           /api/booking :3001│      │/api  │/ws :3002
                ┌────────────▼┐ ┌───▼────────────┐ ┌▼─────────────┐
                │booking (1..N)│ │ core (1..N)    │ │realtime (1..N)│
                └──┬────────┬─┘ │ PHP-FPM :9000   │ └──┬─────────┬─┘
                   │        │   └──┬─────────┬───┘    │         │
                   │        │      │         │        │         │
               ┌───▼──┐  ┌──▼──────▼──┐  ┌───▼───────┐│         │
               │redis │◄─┤  rabbitmq  │◄─┤ postgres  │◄─ workers (ровно 1)
               │ :6379│  │   :5672    │  │   :5432   │
               └──▲───┘  └─────▲──────┘  └───────────┘
                  └────────────┴── realtime ──────────┘
                                   monitoring → realtime :3002/metrics
```

| Роль | Сервисы | Серверов | Порты на `BIND_IP` | Кто подключается |
|---|---|---|---|---|
| `postgres` | PostgreSQL 16 | 1 | 5432 | core, workers |
| `redis` | Redis 7 | 1 | 6379 | booking, realtime |
| `rabbitmq` | RabbitMQ 3 | 1 | 5672 (UI: 127.0.0.1:15672) | core, workers, booking, realtime |
| `workers` | миграции, core-worker, outbox-relay, expirer, scheduler | **ровно 1** | — | — |
| `core` | core-symfony (PHP-FPM) | 1..N | 9000 | gateway |
| `booking` | booking-node | 1..N | 3001 (или диапазон) | gateway |
| `realtime` | realtime-node | 1..N | 3002 (или диапазон) | gateway, monitoring |
| `gateway` | nginx + frontend | 1..N | 80 (публичный) | интернет / TLS-прокси |
| `monitoring` | Prometheus | 1 | UI: 127.0.0.1:9090 | — |

Роли можно совмещать на одном сервере: например, postgres + workers, или redis + rabbitmq.
Тогда в `.env` обеих ролей указывается один и тот же `BIND_IP`.

`workers` ровно один, потому что:
- очередь `seat_events` должна иметь одного потребителя, иначе нарушится порядок событий мест;
- scheduler не должен работать в двух экземплярах.

Если сервер workers упадёт, продажа продолжится, но:
- брони перестанут истекать;
- события из outbox перестанут уходить.

Держите для него резервный сервер с готовым `.env` и запускайте его только после остановки основного.

### Сеть и firewall (обязательно)

Все роли, кроме gateway, публикуют порты **только на внутреннем IP** сервера (`BIND_IP`).
Сами по себе FastCGI (9000), booking и realtime не требуют авторизации на уровне сети,
поэтому закройте лишнее firewall'ом:

| Порт | Разрешить только с |
|---|---|
| 5432 (postgres) | core, workers |
| 6379 (redis) | booking, realtime |
| 5672 (rabbitmq) | core, workers, booking, realtime |
| **9000 (core, FastCGI)** | **gateway** (FastCGI без пароля: кто достучится, тот выполнит любой запрос к API от имени шлюза) |
| 3001.. (booking) | gateway |
| 3002.. (realtime) | gateway, monitoring |
| 80 (gateway) | интернет или ваш TLS-прокси |

Пример для ufw на сервере core (gateway: 10.0.1.5):
```bash
ufw allow from 10.0.1.5 to any port 9000 proto tcp
```
Docker публикует порты в обход правил ufw INPUT. Поэтому опора — `BIND_IP` на внутреннем
интерфейсе плюс правила облачной security group или DOCKER-USER, а не ufw сам по себе.

Трафик между серверами не шифруется. Нужна приватная сеть (VPC / VLAN) или
WireGuard между серверами.

## Порядок развёртывания

### 0. Требования
- Linux, Docker Engine 24+, Compose v2.17+.
- На каждом сервере копия этого каталога (`git clone`), из неё нужны `deploy/<роль>/` и `docker/`.
- Ориентиры по ресурсам:
  - postgres: 4 vCPU / 16 ГБ / SSD;
  - redis, rabbitmq: по 2 vCPU / 4–8 ГБ;
  - core: 4–8 vCPU (`PHP_FPM_MAX_CHILDREN` ≈ 4–8 на ядро);
  - booking и realtime: 1 процесс на ядро.

### 1. Сборка образов (одна машина: сборочный сервер или CI)
```bash
export IMAGE_PREFIX=registry.example.com/pulsetick IMAGE_TAG=$(git rev-parse --short HEAD)
make images push
```
Без registry: `make save` → скопировать `pulsetick-images-<tag>.tar.gz` на серверы →
`docker load < pulsetick-images-<tag>.tar.gz`. `IMAGE_PREFIX` и `IMAGE_TAG` в `.env` ролей
должны совпадать с собранными.

### 2. Ключи JWT (один раз, на одной машине)
```bash
JWT_PASSPHRASE=<тот же, что в deploy/core/.env> make jwt-keys
```
Создаются `secrets/jwt/private.pem` и `secrets/jwt/public/public.pem`. Скопируйте:
- `secrets/jwt/` целиком → серверы **core** и **workers**;
- `secrets/jwt/public/` → серверы **booking** и **realtime**. Закрытый ключ туда не кладите.

Владелец файлов после копирования: `sudo chown -R 82:82 secrets/jwt` (82 = www-data в образе
core). `public.pem` должен быть доступен на чтение всем (`chmod 644`).
Пути можно поменять через `JWT_DIR` и `JWT_PUBLIC_DIR` в `.env`.

### 3. Секреты
Сгенерируйте один раз (`openssl rand -hex 32`, только hex: пароли вставляются в URL) и
впишите **одинаковые** значения во все роли, где они встречаются:

| Переменная | Роли |
|---|---|
| `POSTGRES_PASSWORD` | postgres, core, workers |
| `REDIS_PASSWORD` | redis, booking, realtime |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | rabbitmq, core, workers, booking, realtime |
| `APP_SECRET`, `JWT_PASSPHRASE`, `PAYMENT_*` | core, workers |
| `SEAT_LOCK_TTL_SEC` | core, workers, booking |

### 4. Запуск по ролям, строго в этом порядке
На каждом сервере:
```bash
cd deploy/<роль>
cp .env.example .env      # заполнить: BIND_IP, адреса других ролей, секреты
docker compose config -q  # compose назовёт недостающую переменную
docker compose up -d
```
1. `postgres`, `redis`, `rabbitmq`
2. `workers`: применяет миграции (`core-migrate`: Exited (0)) и запускает фоновые процессы
3. `core` (каждый сервер)
4. `booking`, `realtime` (каждый сервер)
5. `gateway`:
   - `BOOKING_UPSTREAMS`, `CORE_UPSTREAMS`, `REALTIME_UPSTREAMS` — списки `ip:порт` через запятую;
   - адреса читаются при старте, поэтому после изменения списка нужен `docker compose up -d --force-recreate`.
6. `monitoring`: `REALTIME_TARGETS`, тот же список, что `REALTIME_UPSTREAMS`.

Проверка: `curl http://<gateway>/api/booking/health` → 200, `curl http://<gateway>/api/nope` → JSON 404.

### Пример: 7 серверов

| Сервер | IP | Роли |
|---|---|---|
| db | 10.0.1.10 | postgres + workers |
| cache | 10.0.1.20 | redis + rabbitmq + monitoring |
| core-1, core-2 | 10.0.1.31, .32 | core |
| hot-1 | 10.0.1.41 | booking (`BOOKING_REPLICAS=4`, `BOOKING_PORTS=3001-3004`) + realtime (`REALTIME_REPLICAS=2`, `REALTIME_PORTS=3101-3102`) |
| hot-2 | 10.0.1.42 | так же |

Диапазоны портов ролей на одном сервере не должны пересекаться. В диапазоне должно быть
не меньше портов, чем реплик.
| edge | 10.0.1.5 + публичный IP | gateway |

`deploy/gateway/.env` на edge:
```
CORE_UPSTREAMS=10.0.1.31:9000,10.0.1.32:9000
BOOKING_UPSTREAMS=10.0.1.41:3001,10.0.1.41:3002,10.0.1.41:3003,10.0.1.41:3004,10.0.1.42:3001,10.0.1.42:3002,10.0.1.42:3003,10.0.1.42:3004
REALTIME_UPSTREAMS=10.0.1.41:3101,10.0.1.41:3102,10.0.1.42:3101,10.0.1.42:3102
```
`deploy/core/.env`: `TRUSTED_PROXIES=10.0.1.5`. PostgreSQL: `POSTGRES_MAX_CONNECTIONS` ≥
2 × `PHP_FPM_MAX_CHILDREN` + 20. При многих серверах core поставьте перед PostgreSQL PgBouncer.

## Платёжный провайдер

`PAYMENT_PROVIDER=sandbox` **не берёт деньги**: он только для стенда. Для живых продаж нужен адаптер
конкретного провайдера: класс, реализующий `App\Payment\PaymentProvider` в
`services/core-symfony/src/Payment/`, и его имя в `PAYMENT_PROVIDER`. Вебхук провайдера:
`https://<домен>/api/payments/webhook/<provider>`.

## HTTPS

Шлюз слушает HTTP. TLS завершайте перед ним:
- облачный балансировщик;
- Caddy (`reverse_proxy 127.0.0.1:8080`);
- nginx + certbot.

Укажите адрес прокси в `REAL_IP_FROM` (IP или CIDR через запятую), иначе rate limit и логи увидят
адрес прокси вместо клиента. Если прокси на том же хосте, задайте `HTTP_PORT=127.0.0.1:8080`.

## Обновление и откат

1. Соберите и опубликуйте образы с новым `IMAGE_TAG` (шаг 1).
2. Во всех `deploy/*/.env` поставьте новый `IMAGE_TAG`.
3. Выполните `docker compose pull && docker compose up -d` в том же порядке, что при первом запуске: **workers первым**, он применяет миграции.

Пока не обновлены все роли, работают вместе старый и новый код. Поэтому миграции должны быть обратно
совместимы: колонки не удаляются и не переименовываются в одном релизе.

Откат: вернуть прежний `IMAGE_TAG` и `up -d`. Миграции при откате не откатываются.

## Резервные копии

- PostgreSQL, на сервере postgres из корня репозитория: `make backup-db ROLE=postgres` → `backups/*.dump`.
  Восстановление: `pg_restore -U pulsetick -d pulsetick --clean <файл>`. Поставьте в cron и уносите копии с сервера.
- Redis хранит только временные брони и очередь (истина — в PostgreSQL), AOF включён.
- `.env` всех ролей и `secrets/jwt/` храните вместе с бэкапом БД.

## Наблюдение

- Логи: `docker compose logs -f` в каталоге роли. nginx пишет JSON; ротация логов 5×20 МБ на контейнер.
- Prometheus: `ssh -L 9090:127.0.0.1:9090 <monitoring>` → http://localhost:9090.
- RabbitMQ UI: `ssh -L 15672:127.0.0.1:15672 <rabbitmq>`.
- Открыть продажи (тестовые данные): `docker compose exec core-symfony php bin/console app:sales:open <id>` на сервере core.

## Один сервер (все роли вместе)

```bash
cp .env.example .env      # заменить каждый CHANGE_ME
docker compose up -d --build
```
Ключи JWT создаются сами в `./secrets/jwt`, миграции применяются перед стартом.
Масштабирование:
- `BOOKING_REPLICAS` и `REALTIME_REPLICAS`; после изменения `docker compose restart gateway`;
- `PHP_FPM_MAX_CHILDREN`.

## Чего здесь нет (сделать перед реальными продажами)

- Адаптер настоящего платёжного провайдера (см. выше).
- TLS: и снаружи (прокси перед gateway), и между серверами (приватная сеть / WireGuard).
- Отказоустойчивость хранилищ: PostgreSQL, Redis и RabbitMQ в одном экземпляре. Нужна репликация
  (Patroni / managed PostgreSQL, Redis Sentinel, кворумные очереди RabbitMQ) или управляемые сервисы.
- Автоматическое переключение workers на резервный сервер.
- Доставка алертов: Prometheus без Alertmanager. Правила есть, но уведомления никуда не уходят.
- CI/CD: `.github/workflows/deploy-*.yml` — пустые заготовки.
