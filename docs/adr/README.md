# Architecture Decision Records

Формат — [MADR](https://adr.github.io/madr/). Правило проекта: ADR пишется **в момент
принятия решения**, а не в конце. Если решение нельзя объяснить на одной странице
вместе с отклонённой альтернативой — оно ещё не принято.

| # | Решение | Статус |
|---|---|---|
| [0001](0001-modular-monolith.md) | Модульный монолит вместо микросервисов | Accepted |
| [0002](0002-framework-free-domain.md) | Домен без фреймворка, Symfony только в инфраструктуре | Accepted |
| [0003](0003-centrifugo-over-custom-gateway.md) | Centrifugo вместо своего WebSocket-шлюза | Accepted |
| [0004](0004-no-event-sourcing.md) | Отказ от Event Sourcing в пользу журнала domain_events | Accepted |
| [0005](0005-bid-concurrency-strategy.md) | Пессимистичная блокировка как стартовая стратегия конкурентности | Accepted |
| [0006](0006-roadrunner-runtime.md) | RoadRunner как рантайм приложения | Accepted |
| [0007](0007-security-adapter-not-domain-user.md) | Фаервол получает адаптер, а не доменного пользователя | Accepted |
| [0008](0008-utc-microsecond-timestamps.md) | Время хранится в UTC с точностью до микросекунды | Accepted |
| [0009](0009-architecture-rules-are-executable.md) | Архитектурные правила исполняемы, а не декларативны | Accepted |
| [0010](0010-tooling-syntax-floor.md) | Проверка, которая не смогла проверить, обязана падать | Accepted |
| [0011](0011-password-reset.md) | Сброс пароля: час жизни, один ответ на все отказы | Accepted |
| [0012](0012-two-factor-totp.md) | Второй фактор: TOTP, запечатанный секрет, три степени откровенности | Accepted |
| [0013](0013-two-step-sign-in.md) | Вход в два шага: непрозрачный challenge, пять попыток на аккаунт | Accepted |
| [0014](0014-server-rendered-pages-one-island.md) | Страницы рендерит Symfony, островом остаётся комната аукциона | Accepted |
| [0015](0015-object-storage-garage.md) | Хранилище объектов — Garage: MinIO перестал скачиваться | Accepted |
| [0016](0016-transactional-outbox.md) | Transactional outbox: событие пишется в транзакции, которая его вызвала | Accepted |
| [0017](0017-auction-timekeeping.md) | Время аукциона: будильники из собственных событий и цена «не раньше» | Accepted |
| [0018](0018-bidding-lives-in-the-auction.md) | Ставки живут в агрегате Auction; контекста Bidding нет | Accepted |
