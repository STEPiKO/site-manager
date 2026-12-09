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
	@echo 'make verify PHP_VERSION=8.4 — Run unit checks (including site lifecycle), summarize results and save logs'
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

.PHONY: test-python-helper test-python-installer lint-shell verify
test-python-helper:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) python3 -B -m unittest discover -s tests/helper -p 'test_*.py'

test-python-installer:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) python3 -B -m unittest discover -s tests/installer -p 'test_*.py'

lint-shell:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) find scripts helper tests -type f -name '*.sh' -exec bash -c 'result=0; for script; do printf "%s\n" "$$script"; bash -n "$$script" || result=1; done; exit "$$result"' bash {} +

verify:
	@mkdir -p storage/test-logs || exit 1; \
	log_dir=$$(mktemp -d "storage/test-logs/$$(date +%Y%m%d-%H%M%S)-XXXXXX") || exit 1; \
	result=0; total_start=$$(date +%s); \
	printf 'Logs: %s\n\n' "$$log_dir"; \
	printf '%-22s %-6s %8s\n' 'Check' 'Result' 'Time'; \
	for target in test analyse lint test-python-helper test-python-installer lint-shell; do \
		case "$$target" in \
			test) label=PHPUnit ;; \
			analyse) label=PHPStan ;; \
			lint) label=PHP-CS-Fixer ;; \
			test-python-helper) label='Python helper' ;; \
			test-python-installer) label='Python installer' ;; \
			lint-shell) label='Shell syntax' ;; \
		esac; \
		started=$$(date +%s); \
		if $(MAKE) --no-print-directory "$$target" >"$$log_dir/$$target.log" 2>&1; then status=PASS; else status=FAIL; result=1; fi; \
		elapsed=$$(( $$(date +%s) - started )); \
		printf '%-22s %-6s %7ss\n' "$$label" "$$status" "$$elapsed"; \
	done; \
	printf '\nTotal: %ss | Logs: %s\n' "$$(( $$(date +%s) - total_start ))" "$$log_dir"; \
	exit "$$result"

.PHONY: test-bundle
test-bundle:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash tests/installer/production_bundle.sh

.PHONY: test-completion
test-completion:
	cd "$(LARADOCK)" && docker compose exec -T --user=laradock -w "$(PROJECT_PATH)" $(PHP_WORKSPACE) bash tests/installer/completion.sh
