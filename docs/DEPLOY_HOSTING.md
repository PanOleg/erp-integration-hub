# Розгортання на віртуальному хостингу (без Docker)

Публічне демо працює на звичайному віртуальному хостингу: PHP 8.3, MySQL 5.7 або 8, SSH і cron.
Живе демо: https://erp.codairo.com
Docker там недоступний, тому три сервіси з `docker-compose.yml` замінюються так:

| У Docker | На хостингу |
|---|---|
| `web` (Nginx: статика + проксі `/api`) | Apache: коренева тека сайту — `frontend/`, маршрути в `frontend/.htaccess`, вхід API — `frontend/api.php` |
| `app` (PHP-FPM) | PHP 8.3 хостингу, той самий код `app/` |
| `worker` (нескінченний цикл) | cron щохвилини: `php bin/console.php cron:tick` |
| змінні з `docker-compose.yml` | файл `app/.env` (шаблон — `app/.env.example`) |

Код застосунку (`app/`) лежить **поза** кореневою текою сайту, тож через веб доступні лише фронтенд і `api.php`.

## 1. Підготовка в панелі хостингу

1. Створіть сайт (піддомен), наприклад `erp-demo.example.com`, і ввімкніть для нього **PHP 8.3** та SSL.
2. Створіть базу MySQL і користувача з повними правами на неї. Підходить і MySQL 5.7: черга тоді бере задачі
   звичайним `FOR UPDATE` замість `SKIP LOCKED` (версію застосунок визначає сам).
3. Якщо `php -v` у SSH показує не 8.3, у командах нижче використовуйте повний шлях, наприклад `/usr/bin/php8.3`.

## 2. Код і залежності (SSH)

```bash
cd ~
git clone https://github.com/<логін>/<репозиторій>.git erp-demo
cd erp-demo/app

# Composer: якщо на хостингу його немає, підійде локальний composer.phar
curl -sS https://getcomposer.org/installer | php
php composer.phar install --no-dev --optimize-autoloader
```

**Варіант без Git і Composer на сервері:** архів `erp-demo.tar.gz` уже містить `app/vendor`.
Завантажте його в домашню теку (SFTP або `scp`) і розпакуйте: `tar -xzf erp-demo.tar.gz`.

## 3. Конфігурація і база

```bash
cp .env.example .env
nano .env                                  # DB_*, INTERNAL_BASE_URL=https://erp-demo.example.com
php bin/console.php migrate --seed         # схема + демо-дані
```

## 4. Коренева тека сайту

У налаштуваннях сайту вкажіть кореневу теку `~/erp-demo/frontend`.
Якщо панель дозволяє лише фіксовану теку (наприклад `www`), замініть її символьним посиланням:

```bash
mv ~/erp-demo.example.com/www ~/erp-demo.example.com/www.bak
ln -s ~/erp-demo/frontend ~/erp-demo.example.com/www
```

Перевірка: `https://erp-demo.example.com/api/health` повертає `{"status":"ok","db":"ok",…}`.

## 5. Cron

| Розклад | Команда | Навіщо |
|---|---|---|
| `* * * * *` | `cd ~/erp-demo/app && php bin/console.php cron:tick >> ~/erp-demo-cron.log 2>&1` | черга інтеграцій (ТТН, колбеки, ретраї) і трекінг |
| `0 4 * * *` | `cd ~/erp-demo/app && php bin/console.php demo:reset` | щоночі повертає демо-дані: демо публічне, кожен може щось змінити |

Затримка обробки черги — до хвилини. Щоб показати процес одразу, у розділі «Інтеграції» є кнопка «Обробити чергу».

## Оновлення

```bash
cd ~/erp-demo && git pull
cd app && php composer.phar install --no-dev --optimize-autoloader && php bin/console.php migrate
```
