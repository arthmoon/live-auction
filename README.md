# Live Auction

Аукцион в реальном времени: живая трансляция, ставки с субсекундной доставкой,
расчёты после закрытия.

Модульный монолит на PHP 8.4 / Symfony 7.4, домен без фреймворка, CQRS,
transactional outbox, RoadRunner, Centrifugo, LiveKit.

> **Статус: неделя 1 из 16.** Скелет, окружение, тулинг и Shared kernel.
> Домен появляется с недели 3. План — `docs/` и проект `live_auction`.

## Требования

PHP **8.4+**, Composer, Docker. На macOS:

```bash
brew install php@8.4 && brew link --overwrite --force php@8.4
php -v    # должно быть 8.4 или новее
```

Расширения: обязателен `pdo_pgsql`. `redis` и `amqp` — опциональны: без
`ext-redis` кэш и блокировки работают через predis, а `ext-amqp` понадобится
только на неделе 8, когда асинхронный транспорт переедет с Doctrine на RabbitMQ.

Не хочется ставить PHP на хост — есть `make up-app`: приложение поднимается в
контейнере со всеми расширениями. Хостовой путь остаётся основным: на macOS он
заметно быстрее, и наблюдать за воркером RoadRunner проще, когда процесс свой.

## Быстрый старт

```bash
make check-env # проверить, что хост готов (запускается сам внутри make init)
make init      # composer install, бинарь RoadRunner, инфраструктура, миграции
make serve     # приложение под RoadRunner в dev-режиме → http://127.0.0.1:8080
make qa        # всё, что гоняет CI: стиль, PHPStan, deptrac, тесты
```

Проверка, что живо:

```bash
curl http://127.0.0.1:8080/_health
curl http://127.0.0.1:8080/_health/worker
```

`make help` покажет остальное.

## Что поднимается

| Сервис | Порт | Зачем |
|---|---|---|
| PostgreSQL 17 | 5432 | Источник истины. Advisory locks, JSONB, партиционирование |
| Redis | 6379 | Кэш, блокировки, rate limiting |
| RabbitMQ | 5672 / 15672 | Ждёт неделю 8. До тех пор async-транспорт — Doctrine |
| Centrifugo | 8000 | WebSocket: ставки, чат, presence |
| Mailpit | 1025 / 8025 | Почта в разработке |
| RoadRunner | 8080 / 2112 / 2114 | Приложение, Prometheus, health |

## Устройство

```
src/
  Shared/        Money, Clock, AggregateId, AggregateRoot, DomainEvent, Contract
  Identity/      Catalog/  Auction/  Bidding/  Live/  Chat/  Settlement/
  Notification/  Reporting/
       └── каждый контекст: Domain / Application / Infrastructure
```

Три правила, каждое проверяется автоматически, а не на ревью:

1. **Зависимости идут только внутрь.** `Infrastructure → Application → Domain`.
   Обратных нет — `deptrac-layers.yaml`.
2. **Контексты не видят друг друга.** Только интеграционные события в
   `Shared\Contract` — `deptrac-contexts.yaml`.
3. **Домен не знает про фреймворк.** Ни `use Symfony\...`, ни атрибутов Doctrine,
   ни `new DateTimeImmutable()`, ни float в деньгах — PHPStan level 10 плюс два
   собственных правила в `tools/PhpStan/Rule`.

## Решения

Каждое нетривиальное решение записано вместе с отклонённой альтернативой:
[docs/adr](docs/adr/README.md).

Коротко: модульный монолит, а не микросервисы · домен без фреймворка, Slim-адаптер
как доказательство · Centrifugo вместо своего WS-шлюза · Event Sourcing рассмотрен
и отклонён в пользу журнала `domain_events` · `SELECT FOR UPDATE` как стартовая
стратегия конкурентности · RoadRunner как рантайм.

## Про длинноживущие воркеры

Под RoadRunner процесс переживает запрос. Всё, что сервис накопил, накапливается
по-настоящему. Поэтому:

- `/_health/worker` показывает pid, число обслуженных запросов и память воркера
  (под PHP-FPM было бы всегда `requests_served: 1`);
- `WorkerStateLeakTest` гоняет один воркер через 200 запросов и падает, если
  удерживаемая память растёт;
- `max_jobs: 1000` и `max_worker_memory: 256` в `.rr.yaml` — страховка, а не
  решение.

```bash
make serve-prod
RR_BASE_URL=http://127.0.0.1:8080 make test-integration
```

## Качество

| Команда | Что делает |
|---|---|
| `make stan` | PHPStan level 10, strict-rules, два доменных правила |
| `make deptrac` | Границы слоёв и контекстов |
| `make cs` / `make cs-fix` | PER-CS 2.0 + strict types |
| `make test-unit` | Домен, без контейнера и без I/O — должно оставаться быстрым |
| `make test-integration` | Postgres, Redis, RabbitMQ |
| `make infection` | Мутационное тестирование домена, MSI ≥ 85 |
| `make fresh` | Снести всё и поднять заново — проверка, которая имеет значение |
