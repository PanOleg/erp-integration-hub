#!/bin/sh
# Точка входу контейнера: за потреби накочує міграції й демо-дані, потім запускає команду.
set -e

if [ "$RUN_MIGRATIONS" = "1" ]; then
  php bin/console.php migrate --seed
fi

exec "$@"
