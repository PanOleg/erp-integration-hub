-- =============================================================================
--  ERP Integration Hub — схема БД
--  Модулі: довідники → каталог і склад → клієнти → замовлення →
--          кастомні поля → автоматизації → інтеграції → документи
-- =============================================================================

-- ---------- Довідники -------------------------------------------------------

CREATE TABLE warehouses (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(8)   NOT NULL UNIQUE,
    name        VARCHAR(100) NOT NULL,
    country     CHAR(2)      NOT NULL,
    city        VARCHAR(100) NOT NULL
) ENGINE=InnoDB;

-- Статусна машина замовлення: allowed_next — дозволені переходи (JSON-масив кодів).
CREATE TABLE order_statuses (
    code         VARCHAR(32)  PRIMARY KEY,
    name         VARCHAR(64)  NOT NULL,
    color        VARCHAR(16)  NOT NULL,
    sort         SMALLINT     NOT NULL,
    is_final     TINYINT(1)   NOT NULL DEFAULT 0,
    allowed_next JSON         NOT NULL
) ENGINE=InnoDB;

CREATE TABLE settings (
    `key`   VARCHAR(100) PRIMARY KEY,
    `value` TEXT NOT NULL
) ENGINE=InnoDB;

-- ---------- Каталог і склад -------------------------------------------------

CREATE TABLE products (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku            VARCHAR(64)   NOT NULL UNIQUE,
    name           VARCHAR(255)  NOT NULL,
    brand          VARCHAR(100)  NOT NULL DEFAULT '',
    category       VARCHAR(100)  NOT NULL DEFAULT '',
    supplier       VARCHAR(100)  NOT NULL DEFAULT '',
    cost_price     DECIMAL(12,2) NOT NULL DEFAULT 0,   -- собівартість, грн
    price          DECIMAL(12,2) NOT NULL DEFAULT 0,   -- роздрібна ціна, грн
    weight_kg      DECIMAL(8,2)  NOT NULL DEFAULT 0,
    supplier_stock INT           NOT NULL DEFAULT 0,   -- залишок у постачальника (з прайсу)
    is_active      TINYINT(1)    NOT NULL DEFAULT 1,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Залишки: quantity — фізично на складі, reserved — зарезервовано під замовлення.
CREATE TABLE stock (
    product_id   INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    quantity     INT NOT NULL DEFAULT 0,
    reserved     INT NOT NULL DEFAULT 0,
    PRIMARY KEY (product_id, warehouse_id),
    CONSTRAINT fk_stock_product   FOREIGN KEY (product_id)   REFERENCES products (id),
    CONSTRAINT fk_stock_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id)
) ENGINE=InnoDB;

-- ---------- Клієнти ---------------------------------------------------------

CREATE TABLE customers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(255) NOT NULL,
    phone      VARCHAR(20)  NULL UNIQUE,         -- нормалізований: 380XXXXXXXXX
    email      VARCHAR(255) NULL,
    city       VARCHAR(100) NOT NULL DEFAULT '',
    country    CHAR(2)      NOT NULL DEFAULT 'UA',
    type       ENUM('b2c','b2b') NOT NULL DEFAULT 'b2c',
    company    VARCHAR(255) NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_customers_email (email)
) ENGINE=InnoDB;

-- ---------- Замовлення ------------------------------------------------------

CREATE TABLE orders (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number           VARCHAR(32)  NOT NULL UNIQUE,
    source           VARCHAR(32)  NOT NULL,          -- shop / manual / marketplace
    external_id      VARCHAR(64)  NULL,              -- ID у зовнішній системі
    customer_id      INT UNSIGNED NOT NULL,
    status           VARCHAR(32)  NOT NULL,
    payment_method   ENUM('card','cod','invoice') NOT NULL,
    payment_status   ENUM('pending','paid','refunded') NOT NULL DEFAULT 'pending',
    delivery_city    VARCHAR(100) NOT NULL DEFAULT '',
    delivery_address VARCHAR(255) NOT NULL DEFAULT '',
    warehouse_id     INT UNSIGNED NULL,
    stock_state      ENUM('none','reserved','shipped','released') NOT NULL DEFAULT 'none',
    -- Розраховувані поля (перераховує OrderCalculator)
    subtotal         DECIMAL(12,2) NOT NULL DEFAULT 0,
    discount         DECIMAL(12,2) NOT NULL DEFAULT 0,
    total            DECIMAL(12,2) NOT NULL DEFAULT 0,
    cost_total       DECIMAL(12,2) NOT NULL DEFAULT 0,
    margin           DECIMAL(12,2) NOT NULL DEFAULT 0,
    margin_pct       DECIMAL(6,2)  NOT NULL DEFAULT 0,
    weight_kg        DECIMAL(8,2)  NOT NULL DEFAULT 0,
    items_count      INT           NOT NULL DEFAULT 0,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- Захист від дублів: одне зовнішнє замовлення = одне замовлення в ERP.
    UNIQUE KEY uq_orders_external (source, external_id),
    INDEX idx_orders_status (status),
    INDEX idx_orders_created (created_at),
    CONSTRAINT fk_orders_customer  FOREIGN KEY (customer_id)  REFERENCES customers (id),
    CONSTRAINT fk_orders_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
    CONSTRAINT fk_orders_status    FOREIGN KEY (status)       REFERENCES order_statuses (code)
) ENGINE=InnoDB;

CREATE TABLE order_items (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id   INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    sku        VARCHAR(64)   NOT NULL,
    name       VARCHAR(255)  NOT NULL,
    qty        INT           NOT NULL,
    price      DECIMAL(12,2) NOT NULL,
    cost_price DECIMAL(12,2) NOT NULL,
    weight_kg  DECIMAL(8,2)  NOT NULL DEFAULT 0,
    line_total DECIMAL(12,2) NOT NULL,
    CONSTRAINT fk_items_order   FOREIGN KEY (order_id)   REFERENCES orders (id) ON DELETE CASCADE,
    CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB;

CREATE TABLE order_status_history (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED NOT NULL,
    from_status VARCHAR(32)  NULL,
    to_status   VARCHAR(32)  NOT NULL,
    actor       VARCHAR(100) NOT NULL,     -- user / api / automation:#id / integration:carrier
    comment     VARCHAR(255) NULL,
    created_at  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_history_order (order_id),
    CONSTRAINT fk_history_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE order_comments (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id   INT UNSIGNED NOT NULL,
    author     VARCHAR(100) NOT NULL,
    body       TEXT         NOT NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT fk_comments_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE stock_movements (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id   INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    order_id     INT UNSIGNED NULL,
    type         ENUM('reserve','release','ship','receipt','adjust') NOT NULL,
    qty          INT NOT NULL,
    created_at   DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_movements_order (order_id)
) ENGINE=InnoDB;

-- ---------- Кастомні поля (EAV) ---------------------------------------------

CREATE TABLE custom_fields (
    id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity  VARCHAR(32)  NOT NULL,           -- order / customer / product
    code    VARCHAR(64)  NOT NULL,
    name    VARCHAR(100) NOT NULL,
    type    ENUM('string','number','select','bool') NOT NULL,
    options JSON NULL,                       -- варіанти для select
    UNIQUE KEY uq_custom_field (entity, code)
) ENGINE=InnoDB;

CREATE TABLE custom_field_values (
    field_id  INT UNSIGNED NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    value     TEXT NULL,
    PRIMARY KEY (field_id, entity_id),
    CONSTRAINT fk_cfv_field FOREIGN KEY (field_id) REFERENCES custom_fields (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------- Автоматизації (тригери + автоматичні дії) -----------------------

CREATE TABLE automation_rules (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(255) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    event       VARCHAR(64)  NOT NULL,       -- order.created / order.status_changed / shipment.created
    conditions  JSON NOT NULL,               -- [{"field":"order.total","op":"gte","value":20000}]
    actions     JSON NOT NULL,               -- [{"type":"change_status","params":{"status":"paid"}}]
    priority    INT  NOT NULL DEFAULT 100,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rules_event (event, is_active, priority)
) ENGINE=InnoDB;

-- Журнал виконання правил: executed / failed / loop_blocked.
CREATE TABLE automation_runs (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chain_id   VARCHAR(32)  NOT NULL,        -- один ланцюжок каскадних спрацювань
    rule_id    INT UNSIGNED NOT NULL,
    order_id   INT UNSIGNED NOT NULL,
    event      VARCHAR(64)  NOT NULL,
    depth      TINYINT      NOT NULL,
    result     ENUM('running','executed','failed','loop_blocked') NOT NULL,
    details    JSON NULL,
    created_at DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_runs_order (order_id),
    INDEX idx_runs_result (result, created_at)
) ENGINE=InnoDB;

-- ---------- Інтеграції ------------------------------------------------------

-- Transactional outbox: вихідні виклики зовнішніх систем з ретраями.
CREATE TABLE outbox_jobs (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type            VARCHAR(64)  NOT NULL,
    payload         JSON         NOT NULL,
    order_id        INT UNSIGNED NULL,
    status          ENUM('pending','processing','retry','done','dead') NOT NULL DEFAULT 'pending',
    attempts        TINYINT      NOT NULL DEFAULT 0,
    max_attempts    TINYINT      NOT NULL DEFAULT 5,
    next_attempt_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error      TEXT NULL,
    correlation_id  VARCHAR(64)  NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_outbox_due (status, next_attempt_at),
    INDEX idx_outbox_order (order_id)
) ENGINE=InnoDB;

-- Ідемпотентність вхідних вебхуків: подію з тим самим ID обробляємо лише раз.
CREATE TABLE inbound_events (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source      VARCHAR(32)  NOT NULL,
    event_id    VARCHAR(100) NOT NULL,
    received_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_inbound_event (source, event_id)
) ENGINE=InnoDB;

-- Повний журнал обміну з зовнішніми системами (запит/відповідь), секрети замасковані.
CREATE TABLE integration_logs (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    correlation_id   VARCHAR(64)  NOT NULL,
    direction        ENUM('in','out') NOT NULL,
    `system`         VARCHAR(32)  NOT NULL,     -- shop / carrier / supplier / email
    operation        VARCHAR(64)  NOT NULL,
    method           VARCHAR(8)   NOT NULL,
    url              VARCHAR(500) NOT NULL,
    request_headers  JSON NULL,
    request_body     MEDIUMTEXT NULL,
    response_code    SMALLINT NULL,
    response_body    MEDIUMTEXT NULL,
    duration_ms      INT NOT NULL DEFAULT 0,
    status           ENUM('success','error','duplicate') NOT NULL,
    error            VARCHAR(500) NULL,
    order_id         INT UNSIGNED NULL,
    created_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_logs_correlation (correlation_id),
    INDEX idx_logs_order (order_id),
    INDEX idx_logs_created (created_at)
) ENGINE=InnoDB;

-- ---------- Документи та шаблони --------------------------------------------

CREATE TABLE document_templates (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(64)  NOT NULL UNIQUE,
    name       VARCHAR(100) NOT NULL,
    kind       ENUM('print','email') NOT NULL,
    subject    VARCHAR(255) NULL,          -- тема листа для email-шаблонів
    body       MEDIUMTEXT   NOT NULL,      -- Twig: умови {% if %}, цикли {% for %}
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE documents (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id      INT UNSIGNED NOT NULL,
    template_code VARCHAR(64)  NOT NULL,
    kind          ENUM('print','email') NOT NULL,
    title         VARCHAR(255) NOT NULL,
    html          MEDIUMTEXT   NOT NULL,
    created_at    DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    INDEX idx_documents_order (order_id),
    CONSTRAINT fk_documents_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------- Стан мок-перевізника (імітація зовнішньої системи) --------------

CREATE TABLE mock_carrier_shipments (
    ttn        VARCHAR(20)  PRIMARY KEY,
    reference  VARCHAR(64)  NOT NULL UNIQUE,   -- номер замовлення: ідемпотентність на боці перевізника
    payload    JSON         NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
