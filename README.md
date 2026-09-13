# Live Auction

Аукцион в реальном времени: живая трансляция, ставки с субсекундной доставкой,
расчёты после закрытия.

Модульный монолит на PHP 8.4 / Symfony 7.4, домен без фреймворка, CQRS,
transactional outbox, RoadRunner, Centrifugo, LiveKit.

> **Статус: неделя 1 из 16.** Скелет, окружение, тулинг и Shared kernel.
> Домен появляется с недели 3. План — `docs/` и проект `live_auction`.

## Требования

**Docker. Больше ничего.** PHP на хост ставить не нужно — образ, в котором ты
разрабатываешь, и образ, который уедет в продакшн, это одна и та же сборка,
отличающаяся только таргетом. Расхождение «у меня работает» закрыто конструктивно,
а не обещанием.

```bash
make check-env   # проверит docker и скажет, что больше ничего не надо
```

## Быстрый старт

```bash
make init      # собрать образ, поставить зависимости, поднять всё, накатить миграции
make logs      # смотреть, как живёт приложение
make qa        # всё, что гоняет CI: стиль, PHPStan, deptrac, тесты
```

Приложение поднимается вместе с инфраструктурой: `make up` — и на
http://127.0.0.1:8090 уже RoadRunner. Правка в редакторе видна воркеру со
следующего запроса — исходники примонтированы, в dev-конфиге один воркер в
debug-режиме. Перезапуск нужен только после изменений в `.rr.yaml` и `config/`:
`make restart`.

Команды внутрь контейнера:

```bash
make console c="debug:router"
make composer c="require foo/bar"
make sh
```

Отладчик выключен, пока не попросишь: `XDEBUG_MODE=debug make up`.

Хостовые порты задаются в `.env` (`APP_HTTP_PORT` и соседи) — если какой-то уже
занят, меняется одна строка. Внутри контейнера порты не двигаются никогда, поэтому
`RR_BASE_URL` в тестах остаётся `http://127.0.0.1:8080`.

## Что поднимается

| Сервис | Порт | Зачем |
|---|---|---|
| PostgreSQL 17 | 5432 | Источник истины. Advisory locks, JSONB, партиционирование |
| Redis | 6379 | Кэш, блокировки, rate limiting |
| RabbitMQ | 5672 / 15672 | Ждёт неделю 8. До тех пор async-транспорт — Doctrine |
| Centrifugo | 8000 | WebSocket: ставки, чат, presence |
| Mailpit | 1025 / 8025 | Почта в разработке |
| app (RoadRunner) | 8090 / 2112 / 2114 | Приложение, Prometheus, health |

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
make test-worker
```

## Качество

| Команда | Что делает |
|---|---|
| `make stan` | PHPStan level 10, strict-rules, два доменных правила |
| `make deptrac` | Границы слоёв и контекстов |
| `make cs` / `make cs-fix` | PER-CS 2.0 + strict types |
| `make test-unit` | Домен, без контейнера и без I/O — должно оставаться быстрым |
| `make test-integration` | Postgres, Redis, RabbitMQ |
| `make test-worker` | 200 запросов в один воркер, падает на росте памяти |
| `make infection` | Мутационное тестирование домена, MSI ≥ 85 |
| `make fresh` | Снести всё и поднять заново — проверка, которая имеет значение |
