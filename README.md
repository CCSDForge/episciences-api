# episciences-api
## About Episciences REST API

[![Continuous Integration](https://github.com/CCSDForge/episciences-api/actions/workflows/ci.yml/badge.svg)](https://github.com/CCSDForge/episciences-api/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/CCSDForge/episciences-api/branch/main/graph/badge.svg)](https://codecov.io/gh/CCSDForge/episciences-api)
[![PHP Version](https://img.shields.io/badge/php-%5E8.4-blue)](https://www.php.net/)
[![Symfony](https://img.shields.io/badge/Symfony-7.0-black)](https://symfony.com/)
[![License](https://img.shields.io/github/license/CCSDForge/episciences-api)](LICENSE)
[![Docker](https://img.shields.io/badge/docker-%230db7ed.svg?&logo=docker&logoColor=white)](https://www.docker.com/)
[![API Platform](https://img.shields.io/badge/API%20Platform-3.2-blue)](https://api-platform.com/)

The Episciences REST API can be used with **authentication and authorisation**.

Authentication is reserved exclusively for users of one of the Episciences journals, so, it is vital to recover
your **API password** - once you have logged on to the journal site - via **My space > Reset my API password**.

### Get the authentication token with a POST request

#### The API is called up securely via a JWT token, which can be retrieved via "/api/login" endpoint: 

> **_NOTE:_** `About "code": you have to use only the journal's code (e.g. "code": "epijinfo")`.

```
curl -X 'POST' \
'https://api-preprod.episciences.org/api/login' \
-H 'accept: application/json' \
-H 'Content-Type: application/json' \
-d '{
"username": "login",
"password": "api pwd",
"code": "journal’s code (e.g. epijinfo)"
}'
```

#### Response type:

`{"token":"eyJ0eXAiOiJKV1….", refresh_token":"3ff818151dd…"}`

The token expires after **one hour**.
The refresh_token expires after **one month**.

It is possible to generate a new token without asking the user to enter these identifiers via "api/token/refresh":

```
curl -X 'POST' \
'https://api-preprod.episciences.org/api/token/refresh' \
-H 'accept: application/json' \
-H 'Content-Type: application/json' \
-d '{
"refresh_token": "3ff818151dd…"
}'
```


#### To check that you're connected and as an example of how to use it: 

```
curl -X 'GET' \
'https://api-preprod.episciences.org/api/me' \
-H 'accept: application/ld+json' \
-H 'Authorization: Bearer eyJ0eXAiOiJKV1….'
```

**To explore the available endpoints: https://api-preprod.episciences.org/api**

## Testing the API Manually

1. Expand /api/login, click the Try it out button and enter your account information.
2. Next, press the execute button, it will respond with a failed or passed result.
3. In this case, we get the passed result response, with response code 200.
4. Take the token string and put it in Authorize.
5. After the authorization step, we are now ready to test the API

## Development Setup

This section covers setting up the Episciences API for local development using Docker.

### Prerequisites

Before starting, ensure you have the following installed:

- **Docker** and **Docker Compose** - [Install Docker](https://docs.docker.com/get-docker/)
- **Git** - For cloning the repository
- **OpenSSL** - For SSL certificate generation (automatically checked by Makefile)

### Quick Start

1. **Clone the repository:**
   ```bash
   git clone <repository-url>
   cd episciences-api
   ```

2. **Start the development environment:**
   ```bash
   make up
   ```
   This command will:
   - Automatically generate SSL certificates for HTTPS development
   - Start all required containers (PHP-FPM, Apache, MySQL)
   - Set up the complete development environment

3. **Add the local domain to your hosts file:**
   ```bash
   echo "127.0.0.1 api-dev.episciences.org" | sudo tee -a /etc/hosts
   ```

4. **Access the application:**
   - **API Documentation:** https://api-dev.episciences.org:8443/api/docs
   - **Interactive API Explorer:** https://api-dev.episciences.org:8443/api
   - **Main Application:** https://api-dev.episciences.org:8443/

### Development Environment

#### Available Make Commands

Run `make help` to see all available commands. Key commands for development:

```bash
# Environment Management
make up                # Start all containers (auto-generates SSL certificates)
make up-xdebug         # Start all containers with Xdebug step-debugging (port 9003)
make down              # Stop all containers
make restart           # Restart all containers
make status            # Check container status
make logs              # Follow container logs

# Development Tools
make enter-container-php # Enter PHP container for debugging
make docker-mysql      # Access MySQL database
make docker-test       # Run PHPUnit tests in container
make docker-test-coverage # Run tests with HTML coverage in container
make phpstan           # Run PHPStan static analysis (in container)
make rector            # Run Rector refactoring tool (in container)
make check             # Run both PHPStan and Rector

# SSL Certificate Management
make ssl-certs         # Generate SSL certificates manually
make ssl-clean         # Remove SSL certificates
```

With `make up-xdebug`, every web request starts a debugging session (listen on port 9003, path mapping `/var/www/html` → project root). Console commands connect only when triggered:

```bash
docker compose exec -e XDEBUG_TRIGGER=1 php php bin/console <command>
```

#### HTTPS Development Setup

The development environment uses HTTPS with a local domain for production-like conditions:

- **Domain:** `api-dev.episciences.org`
- **HTTPS Port:** `8443`
- **HTTP Port:** `8080` (redirects to HTTPS)

**Important:** You'll see a browser security warning because we use self-signed certificates for development. This is normal - click "Advanced" → "Proceed to api-dev.episciences.org" to continue.

#### SSL Certificate Management

SSL certificates are automatically generated when you run `make up`. Key points:

- Certificates are **not committed** to the repository for security
- Each developer generates their own certificates locally
- Certificates are valid for 1 year and include proper server authentication extensions
- Use `make ssl-clean ssl-certs` to regenerate certificates if needed

### Testing & Development Workflow

#### Running Tests

The project uses **PHPUnit 11** for testing.

```bash
# Run tests in Docker container (recommended)
make docker-test

# Run tests with HTML coverage (Docker)
make docker-test-coverage # Report generated at coverage/index.html

# Run tests locally (requires local PHP 8.5.13+ setup)
make test
make test-unit          # Unit tests only
make cov                # Local tests with coverage (requires Xdebug or PCOV)
```

#### Static Analysis

We use **PHPStan V2** and **Rector V2** to ensure code quality and handle automated refactoring. These tools run inside the PHP container.

```bash
# Run PHPStan (default Level 1 on 'src')
make phpstan 

# Custom PHPStan run
make phpstan LEVEL=6 TARGET=tests

# Run Rector (applies changes)
make rector

# Dry run Rector (see diff only)
make rector DRY_RUN=1

# Run both tools
make check
```


## Deployment

Automated deployment is handled via Ansistrano (preprod → `preprod` branch, production → `main` branch).
See the [Deployment Guide](docs/deployment.md) for full setup and usage instructions.

#### Database Access

```bash
# Access MySQL via container
make docker-mysql

# Or connect with external tools using:
# Host: localhost
# Port: 3306
# User: root
# Password: root
# Database: episciences
```

#### Development URLs

- **API Documentation:** https://api-dev.episciences.org:8443/api/docs
- **OpenAPI Spec:** https://api-dev.episciences.org:8443/api/docs.json
- **Symfony Profiler:** https://api-dev.episciences.org:8443/_profiler

#### Troubleshooting

**Common Issues:**

1. **"Connection refused" error:** Check if containers are running with `make status`

2. **"SSL certificate error":** This is expected for self-signed certificates - proceed past the browser warning

3. **"Port already in use":** Stop existing containers with `make down` or check for conflicting services on ports 8080, 8443, 3306

4. **Permission issues:** Ensure Docker has proper permissions and your user is in the docker group

5. **SSL certificate issues:** Regenerate certificates with `make ssl-clean ssl-certs`

**Getting Help:**

- Run `make help` to see all available commands
- Check container logs with `make logs`  
- Verify setup with `make check-prereqs`
