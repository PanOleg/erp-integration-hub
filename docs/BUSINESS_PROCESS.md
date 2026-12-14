# Бізнес-процес обробки замовлення

## Статусна модель

Дозволені переходи зберігаються в `order_statuses.allowed_next`. Будь-яка спроба іншого переходу — через API,
інтерфейс чи правило автоматизації — повертає `422`.

```mermaid
stateDiagram-v2
    [*] --> new
    new --> confirmed
    new --> cancelled
    confirmed --> paid
    confirmed --> assembling: накладений платіж
    confirmed --> new: повернути на уточнення
    confirmed --> cancelled
    paid --> assembling
    paid --> cancelled
    assembling --> shipped: створено ТТН
    assembling --> cancelled
    shipped --> delivered: трекінг перевізника
    delivered --> [*]
    cancelled --> [*]
```

## Процес (у нотації, близькій до BPMN)

```mermaid
flowchart TD
    start([Вебхук магазину]) --> sig{Підпис HMAC вірний?}
    sig -- ні --> r401[401, запис у журнал]
    sig -- так --> dup{X-Event-Id вже був?}
    dup -- так --> r200[200 duplicate]
    dup -- ні --> valid{Payload валідний?}
    valid -- ні --> r422[422 з переліком полів]
    valid -- так --> create[Створити замовлення,\nзнайти або створити клієнта]
    create --> evCreated{{order.created}}
    evCreated --> vip[Правило: сума ≥ 30 000 → VIP + коментар]
    evCreated --> codAuto{COD і є телефон?}
    codAuto -- так --> confirmed[Статус: Підтверджено]
    codAuto -- ні --> manager[Менеджер підтверджує вручну]
    manager --> confirmed
    confirmed --> reserve[Резерв на складі країни клієнта\nабо на іншому складі]
    reserve --> mail1[Лист «замовлення підтверджено»]
    confirmed --> pay{Спосіб оплати}
    pay -- картка/рахунок --> paid[Оплачено]
    pay -- накладений платіж --> assembling
    paid --> assembling[Комплектується]
    assembling --> packing[Пакувальний лист]
    assembling --> job[[Outbox: створити ТТН]]
    job --> carrier{Перевізник відповів}
    carrier -- 2xx --> shipped[Відправлено + ТТН]
    carrier -- 5xx / таймаут --> retry[Повтор: 5, 10, 20, 40 с]
    retry --> job
    carrier -- 4xx --> dead[dead: інцидент, див. INCIDENTS.md]
    shipped --> cb[[Outbox: callback магазину]]
    shipped --> mail2[Лист із ТТН]
    shipped --> track[Воркер опитує трекінг]
    track --> delivered([Доставлено])
```

## Правила автоматизацій

| # | Подія | Умови | Дії |
|---|---|---|---|
| 1 | order.created | сума ≥ 30 000 | `cf.priority = VIP`, коментар менеджеру |
| 2 | order.created | COD і є телефон | статус → confirmed |
| 3 | status_changed | → confirmed | резерв на складі, лист клієнту |
| 4 | status_changed | → confirmed і COD | статус → assembling |
| 5 | status_changed | → paid | рахунок-фактура, статус → assembling |
| 6 | status_changed | → assembling | пакувальний лист, задача на ТТН |
| 7 | shipment.created | — | статус → shipped, callback магазину, лист із ТТН |
| 8 | status_changed | → cancelled | зняти резерв |
| 9 | status_changed | → delivered і джерело — магазин | callback магазину |
| 10–11 | status_changed | навмисно створюють цикл | вимкнені за замовчуванням |
