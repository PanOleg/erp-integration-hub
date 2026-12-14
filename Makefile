# Короткі команди для роботи з проєктом. Усе виконується в Docker.
.PHONY: up down restart logs test reset sh db newman

up:        ## Зібрати й запустити
	docker compose up -d --build
	@echo "Інтерфейс: http://localhost:$${APP_PORT:-8088}  ·  Adminer: http://localhost:$${ADMINER_PORT:-8089}"

down:      ## Зупинити (дані БД зберігаються у volume)
	docker compose down

restart:
	docker compose restart app worker

logs:      ## Логи воркера черги
	docker compose logs -f worker

test:      ## PHPUnit: unit + інтеграційні тести на базі erp_test
	docker compose exec app vendor/bin/phpunit

reset:     ## Повернути демо-дані
	docker compose exec app php bin/console.php demo:reset

sh:        ## Shell у контейнері застосунку
	docker compose exec app sh

db:        ## MySQL-консоль
	docker compose exec db mysql -uerp -perp erp

newman:    ## Прогнати Postman-колекцію
	docker run --rm -v "$$PWD/postman:/etc/newman" postman/newman:alpine run collection.json -e environment.json --env-var baseUrl=http://host.docker.internal:$${APP_PORT:-8088}
