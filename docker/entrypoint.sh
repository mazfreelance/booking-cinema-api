#!/usr/bin/env bash
set -e

# --- Environment ---------------------------------------------------------
# The project-root .env is bind-mounted from the host, so anything written
# here (initial copy, generated key) lands in the project folder, not just
# the container's filesystem.

# Create .env from the example on first boot if the host doesn't have one yet.
if [ ! -f .env ]; then
    cp .env.example .env
fi

# Generate an app key only when one isn't already present in .env. Using a
# grep guard (instead of --force on every boot) keeps the existing key stable
# and avoids races between containers sharing the mounted file.
if ! grep -qE '^APP_KEY=base64:.+' .env; then
    echo "Generating application key..."
    php artisan key:generate --force
fi

# --- Database & API docs (main web container only) -----------------------
# Controlled by RUN_MIGRATIONS so worker/scheduler/reverb containers skip it.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    # 1. Wait until the database accepts connections (without mutating it).
    #    getPdo() just opens the connection and is engine-agnostic (works on
    #    both MySQL and MariaDB, unlike db:show which reads performance_schema).
    echo "Waiting for database..."
    until php artisan tinker --execute="DB::connection()->getPdo();" >/dev/null 2>&1; do
        echo "Database not ready yet, retrying in 3s..."
        sleep 3
    done

    # 2. Decide whether this is a fresh database (no migrations applied yet).
    APPLIED_MIGRATIONS="$(php artisan migrate:status 2>/dev/null | grep -c 'Ran' || true)"

    # 3. Apply migrations (idempotent — already-run migrations are skipped).
    echo "Running migrations..."
    php artisan migrate --force

    # 4. Seed only on a fresh database to avoid duplicate-key errors on reboot.
    if [ "${APPLIED_MIGRATIONS}" = "0" ]; then
        echo "Fresh database detected, seeding..."
        php artisan db:seed --force
    else
        echo "Existing data detected, skipping seed."
    fi
    echo "Database ready."

    # 5. Generate the OpenAPI/Swagger docs served at /docs.
    echo "Generating API documentation..."
    php artisan l5-swagger:generate || echo "Swagger generation skipped."
fi

exec "$@"
