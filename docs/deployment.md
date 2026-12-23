# Deployment Guide (Ansistrano)

This project uses **Ansistrano** (Ansible-based, Capistrano-style) for zero-downtime deployments with rolling PHP-FPM restarts (`serial: 1`).
All deployment files live in `deployment/`.

## Environments

| Environment | Branch    | Symfony env | Inventory                                      | Local env file            |
|-------------|-----------|-------------|------------------------------------------------|---------------------------|
| preprod     | `preprod` | `preprod`   | `deployment/ansible/inventory/preprod.ini`     | `.env.preprod.local`      |
| production  | `main`    | `prod`      | `deployment/ansible/inventory/production.ini`  | `.env.production.local`   |

Deploy directory on every VM: configured via `ansistrano_deploy_to` in each environment's gitignored `secrets.yml` (local disk on each VM, keeping `2` releases). Below, `/path/to/deploy` represents this path.

## Prerequisites (local machine)

1. **Install `ansible-core`** (on Debian/Ubuntu, via `pipx`):
   ```bash
   pipx install ansible-core
   ```
2. **Install Ansistrano roles and required collections** (installed into `~/.ansible/roles`):
   ```bash
   cd deployment/ansible
   ansible-galaxy install -r requirements.yml
   ansible-galaxy collection install community.general ansible.posix
   ```
3. **Node.js** available locally to build Encore assets (`public/build/`) using the vendored Yarn CLI (`.yarn/releases/yarn-4.10.3.cjs`).
4. SSH access to the target servers with the deploy user configured in `secrets.yml`.

## Project Structure

```
deployment/
├── ansible/
│   ├── ansible.cfg
│   ├── deploy.yml                      # Two-play deploy (parallel build + serial: 1 PHP-FPM restart)
│   ├── rollback.yml                    # Rollback + serial: 1 PHP-FPM restart
│   ├── requirements.yml                # Pinned Ansistrano role versions
│   ├── group_vars/
│   │   ├── all.yml                     # Shared config (repo, deploy_to, shared paths, PHP/Composer)
│   │   ├── preprod/
│   │   │   ├── vars.yml                # Preprod branch, symfony_env, local_env_secrets_file
│   │   │   ├── secrets.yml.example     # Template (commit this)
│   │   │   └── secrets.yml             # Real ansible_user and ansistrano_deploy_to (gitignored)
│   │   └── production/
│   │       ├── vars.yml                # Production branch, symfony_env, local_env_secrets_file
│   │       ├── secrets.yml.example     # Template (commit this)
│   │       └── secrets.yml             # Real ansible_user and ansistrano_deploy_to (gitignored)
│   ├── inventory/
│   │   ├── preprod.ini.example         # Preprod inventory template (commit this)
│   │   ├── preprod.ini                 # Real preprod inventory (gitignored)
│   │   ├── production.ini.example      # Production inventory template (commit this)
│   │   └── production.ini              # Real production inventory (gitignored)
│   └── tasks/
│       ├── upload-env.yml              # Uploads local .env.<env>.local to shared/.env.local
│       └── build.yml                   # Composer PHAR, version.php, assets sync, dump-env, cache
└── production/
    └── logrotate-episciences-api.conf.template
```

## Server Requirements

Each target server must have:
- PHP 8.4 + `php8.4-fpm`, both 8.4.28 or later (`"php": "^8.4.28"` in `composer.json`; earlier 8.4 releases have known vulnerabilities). Check both runtimes before deploying: `/usr/bin/php8.4 -v` and `php-fpm8.4 -v`.
- `git` and `rsync` available in `$PATH`.
- Apache configured to serve from `/path/to/deploy/current/public/`.
- **No Node.js, no Yarn, and no global Composer are required on the servers** (`public/build/` is built locally once and synced via `rsync`; `composer.phar` is downloaded and verified automatically into `/path/to/deploy/shared/composer.phar`).

### Sudoers (on each server)

The deploy user needs passwordless sudo to restart `php8.4-fpm`:

```sudoers
# /etc/sudoers.d/<deploy-user>
<deploy-user> ALL=(ALL) NOPASSWD: /bin/systemctl restart php8.4-fpm
```

## Initial Server Setup (one-time per server)

### 1. Create the deployment directory

```bash
sudo mkdir -p /path/to/deploy/shared/var/log /path/to/deploy/shared/config/jwt
sudo chown -R <deploy-user>:www-data /path/to/deploy
sudo chmod 2750 /path/to/deploy
sudo chmod 2775 /path/to/deploy/shared/var/log
```

### 2. Upload the JWT keypair

JWT keys are never committed to git. Place them in `/path/to/deploy/shared/config/jwt/`:

```bash
# copy private.pem and public.pem into /path/to/deploy/shared/config/jwt/
sudo chown <deploy-user>:www-data /path/to/deploy/shared/config/jwt/*.pem
sudo chmod 640 /path/to/deploy/shared/config/jwt/private.pem
sudo chmod 644 /path/to/deploy/shared/config/jwt/public.pem
```

### 3. Configure log rotation (recommended)

Monolog rotating files are uncompressed by default. To keep log disk usage bounded on every VM:

```bash
sudo cp deployment/production/logrotate-episciences-api.conf.template /etc/logrotate.d/episciences-api
# Replace /path/to/deploy with your real ansistrano_deploy_to path
```

### 4. Logs and caches policy

- `var/log` is symlinked to `/path/to/deploy/shared/var/log` (local to each VM).
- `var/cache/<env>` is **per-release** and **never shared** (nor placed on a shared NFS mount), ensuring atomic deployments and instant rollbacks.
- Keep `LOG_PATH=` and `CACHE_PATH=` empty in `.env.preprod.local` and `.env.production.local` so `src/Kernel.php` uses Symfony's default `var/log` and `var/cache/<env>` paths without affecting Docker's `.env`.

## Local Configuration (one-time per developer / CI machine)

Copy the example files and fill in real values (all target files are gitignored):

```bash
# Inventories, deploy users and deploy path (ansible_user, ansistrano_deploy_to)
cp deployment/ansible/inventory/preprod.ini.example deployment/ansible/inventory/preprod.ini
cp deployment/ansible/group_vars/preprod/secrets.yml.example deployment/ansible/group_vars/preprod/secrets.yml

cp deployment/ansible/inventory/production.ini.example deployment/ansible/inventory/production.ini
cp deployment/ansible/group_vars/production/secrets.yml.example deployment/ansible/group_vars/production/secrets.yml

# Environment secrets (uploaded automatically to shared/.env.local on every deploy)
cp .env.preprod.local.example .env.preprod.local
cp .env.production.local.example .env.production.local
```

## Deploying

From the project root:

```bash
# Preprod (branch preprod)
make deploy-preprod

# Production (branch main)
make deploy-production
# or alias:
make deploy-main

# Specific tag (production by default, or ENV=preprod)
make deploy-tag TAG=v2.1.0
make deploy-tag TAG=v2.1.0 ENV=preprod

# Specific branch, tag, or commit SHA
make deploy-preprod REF=my-branch
make deploy-production REF=<sha>
```

Useful Ansible extra vars (when calling `ansible-playbook` directly from `deployment/ansible/`):

- `-e "build_assets_locally=false"`: reuse the existing local `public/build/` instead of rebuilding with Yarn/Encore.
- `-e "update_composer=true"`: force re-downloading the latest Composer 2 PHAR into `shared/composer.phar`.

## Rolling Back

Reverts the `current` symlink to the previous release and performs a rolling `php8.4-fpm` restart (`serial: 1`) without touching the database:

```bash
make rollback-preprod
make rollback-production
```

## Database Migrations

Migrations are **always run manually** after a successful deploy:

```bash
ssh <deploy-user>@<server>
cd /path/to/deploy/current
/usr/bin/php8.4 bin/console doctrine:migrations:migrate --no-interaction
```

Run on one server first, verify, then on the remaining servers.

## Deployment Workflow

When `deploy.yml` runs:

1. **Play 1 (parallel across target hosts)**:
   - Builds Encore assets locally once (`node .yarn/releases/yarn-4.10.3.cjs install --immutable` and `build`) and checks `public/build/manifest.json` exists.
   - Clears stale git remote refs and lock files in `/path/to/deploy/repo`.
   - Clones/updates the git ref into a new timestamped directory under `releases/`.
   - Runs `tasks/upload-env.yml` (`before_symlink_shared`): uploads `.env.<env>.local` to `shared/.env.local` (`mode 0640`).
   - Symlinks shared paths (`var/log`, `config/jwt`) and `.env.local` into the release.
   - Runs `tasks/build.yml` (`before_symlink`):
     - Downloads and SHA-256 verifies Composer 2 into `shared/composer.phar` if missing (or if `update_composer=true`).
     - Generates `version.php` from the tag/branch/SHA read in `repo/`.
     - Syncs locally built `public/build/` into the release.
     - Runs `/usr/bin/php8.4 shared/composer.phar install --no-dev --optimize-autoloader --no-interaction --no-progress`.
     - Runs `/usr/bin/php8.4 shared/composer.phar dump-env <symfony_env>`.
     - Runs `/usr/bin/php8.4 bin/console cache:clear --env=<symfony_env> --no-debug`.
     - Ensures `var/cache` is group-writable (`g+rwX`) for PHP-FPM.
   - Atomically switches the `current` symlink to the new release.
   - Cleans up old releases (keeping the last 2).
2. **Play 2 (`serial: 1`)**:
   - Restarts `php8.4-fpm` one server at a time (`sudo /bin/systemctl restart php8.4-fpm`).
