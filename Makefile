# Production helpers (repository root).
#
# Build machine:
#   make images push                  build + push all images (IMAGE_PREFIX / IMAGE_TAG)
#   make save                         no registry: images -> pulsetick-images-<tag>.tar.gz
#   JWT_PASSPHRASE=... make jwt-keys  token key pair, once -> secrets/jwt
#
# Separate servers (deploy/<role>/.env filled in):
#   make role-check ROLE=core         validate the role's .env
#   make role-up ROLE=core            start / update the role on this server
#   make backup-db ROLE=postgres      on the postgres server
#
# One host, all roles (docker-compose.yml + .env): check, build, up, down, ps, logs, migrate, backup-db.
DC = docker compose
BUILD = docker compose -f docker-compose.build.yml
IMAGE_PREFIX ?= pulsetick-prod
IMAGE_TAG ?= latest
export IMAGE_PREFIX IMAGE_TAG
# Empty: the one-host stack; ROLE=postgres: deploy/postgres.
ROLE ?=
PROJECT = $(if $(ROLE),--project-directory deploy/$(ROLE) -f deploy/$(ROLE)/docker-compose.yml,)

.PHONY: images push save jwt-keys role-check role-up check build up down ps logs migrate backup-db

images:
	$(BUILD) build --pull

push:
	$(BUILD) push

save:
	docker save $(foreach s,core-symfony booking-node realtime-node gateway,$(IMAGE_PREFIX)/$(s):$(IMAGE_TAG)) | gzip > pulsetick-images-$(IMAGE_TAG).tar.gz

jwt-keys:
	sh scripts/jwt-keys.sh

role-check:
	$(DC) $(PROJECT) config -q && echo "$(ROLE): compose config OK"

role-up:
	$(DC) $(PROJECT) up -d --remove-orphans

# ---------------------------------------------------------------- one host
check:
	$(DC) config -q && echo "compose config OK"

build:
	$(DC) build --pull

up:             ## runs migrations first
	$(DC) up -d --build --remove-orphans

down:           ## data volumes are kept
	$(DC) down

ps:
	$(DC) $(PROJECT) ps

logs:
	$(DC) $(PROJECT) logs -f --tail=100

migrate:
	$(DC) run --rm core-migrate

backup-db:      ## one host, or ROLE=postgres on the database server
	mkdir -p backups
	$(DC) $(PROJECT) exec -T postgres sh -c 'pg_dump -U "$$POSTGRES_USER" -Fc "$$POSTGRES_DB"' > backups/pulsetick-$$(date +%Y%m%d-%H%M%S).dump
