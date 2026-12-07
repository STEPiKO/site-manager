LARADOCK ?= ../laradock_new
PROJECT_PATH ?= /var/www/site-manager
-include .php-version.mk
PHP_VERSION ?= 8.4
unexport PHP_VERSION
PHP_WORKSPACE ?= workspace$(subst .,,$(PHP_VERSION))
export COMPOSE_FILE := docker-compose.yml:docker-compose.php82.yml:docker-compose.php-modern.yml
NODE_WORKSPACE ?= workspace
COMPOSER_ARGS ?= install
ARTISAN_ARGS ?=

.DEFAULT_GOAL := help
.PHONY: help workspace laravel-workspace laravel-workspace-root node-workspace docker-laravel-up composer laravel-artisan

help:
	@echo 'make php-build              — Build workspace and FPM 8.4/8.5'
	@echo 'make php-up PHP_VERSION=8.5 — Start selected runtime without building'
	@echo 'make php-switch PHP_VERSION=8.5 — Switch HTTP and default CLI version'
	@echo 'PHP_VERSION=8.4 (default) or PHP_VERSION=8.5'
	@echo 'make workspace-build        — Build PHP 8.4 and 8.5 images'
	@echo 'make workspace-up           — Start selected PHP workspace'
	@echo 'make workspace              — PHP workspace (laradock)'
	@echo 'make laravel-workspace-root — PHP workspace (root)'
	@echo 'make node-workspace         — Node workspace'
	@echo 'make docker-laravel-up      — Start Laradock services'
	@echo 'make composer COMPOSER_ARGS="install"'
	@echo 'make laravel-artisan ARTISAN_ARGS="list"'

workspace: laravel-workspace

.PHONY: php-build php-up php-switch
php-build:
	cd "$(LARADOCK)" && docker compose build workspace84 workspace85 php-fpm84 php-fpm85

php-up:
	cd "$(LARADOCK)" && docker compose up -d --no-build $(PHP_WORKSPACE) php-fpm$(subst .,,$(PHP_VERSION))

php-switch:
	python3 scripts/php-switch.py "$(LARADOCK)" "$(PHP_VERSION)"

.PHONY: workspace-build workspace-up
workspace-build:
	cd "$(LARADOCK)" && docker compose build workspace84 workspace85

workspace-up:
	cd "$(LARADOCK)" && docker compose up -d $(PHP_WORKSPACE)

laravel-workspace:
	cd "$(LARADOCK)" && docker compose exec --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash

laravel-workspace-root:
	cd "$(LARADOCK)" && docker compose exec --user=root -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash

node-workspace:
	cd "$(LARADOCK)" && docker compose exec --user=laradock -w "$(PROJECT_PATH)" $(NODE_WORKSPACE) bash

docker-laravel-up:
	cd "$(LARADOCK)" && docker compose up -d --no-build nginx php-fpm mariadb redis workspace $(PHP_WORKSPACE) php-fpm$(subst .,,$(PHP_VERSION))

composer:
	cd "$(LARADOCK)" && docker compose exec --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) composer $(COMPOSER_ARGS)

laravel-artisan:
	cd "$(LARADOCK)" && docker compose exec --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php artisan $(ARTISAN_ARGS)

.PHONY: test analyse lint format cli check
CLI ?= server
CLI_ARGS ?= info
test:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php vendor/bin/phpunit
analyse:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php vendor/bin/phpstan analyse --no-progress
lint:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php vendor/bin/php-cs-fixer fix --dry-run --diff
format:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php vendor/bin/php-cs-fixer fix
cli:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) php bin/$(CLI) $(CLI_ARGS)
check: test analyse lint

.PHONY: test-bundle
test-bundle:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash tests/installer/production_bundle.sh

.PHONY: test-completion
test-completion:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash tests/installer/completion.sh
