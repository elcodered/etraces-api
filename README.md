<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).


## GitHub Actions deployment

`.github/workflows/deploy.yml` tests pushes and pull requests involving development/main. Pushes to main, including merged development changes, deploy only after tests pass and the repository variable `AUTO_DEPLOY_ENABLED` is set to `true`. Leave it unset while reviewing setup. Main is the release branch; protect it with required pull requests and the `test` check. A manual workflow run deploys only when main is selected.

The API and web have separate workflows. Merge/deploy backward-compatible API changes before frontend changes that depend on them; the pair is not an atomic release. GitHub-hosted runners connect through Tailscale and ordinary SSH. No persistent runner is installed on production.

### GitHub configuration in each repository

Create a `production` Environment restricted to main. For automatic deployment, do not require a manual Environment review. Set Environment variables `DEPLOY_HOST=100.117.86.68` and `DEPLOY_USER=law`. Add Environment secrets:

- `TS_OAUTH_CLIENT_ID` and `TS_OAUTH_SECRET`: a Tailscale OAuth client permitted to create ephemeral devices with `tag:ci`. Define that tag and restrict it to the production server on TCP 22. Configure Tailscale SSH policy too if that feature is enabled.
- `DEPLOY_SSH_KEY`: a dedicated private SSH key whose public key is authorized for the production account.
- `DEPLOY_KNOWN_HOSTS`: the verified SSH host key entry for the production address. Verify its fingerprint through a trusted server session.

See https://tailscale.com/docs/integrations/github/github-action for OAuth setup. Environment settings alone do not enable deployment: the repository-level `AUTO_DEPLOY_ENABLED=true` switch is also required.

### One-time server cutover (review before executing)

The existing server `/home/law/Documents/etraces` is an older combined Git repository. Do not reset, clean, or overwrite it. Reconcile its local-only code into development first. Prepare NEW separate main-branch clones at `/home/law/etraces-production/etraces-api` and `/home/law/etraces-production/etraces-web`. Configure read-only GitHub authentication for server-side `git fetch`. It is separate from the GitHub Actions SSH key.

Install `.github/production.env.example` as `~/.config/etraces/deploy.env` with mode 600, adjusting tool paths. Configure the same file for both workflows. Keep backups outside either clone. For MySQL backups create `~/.config/etraces/mysql-backup.cnf` with mode 600:

```ini
[client]
host=127.0.0.1
port=3306
user=YOUR_BACKUP_USER
password=YOUR_BACKUP_PASSWORD
```

The configured database name and credentials must match Laravel's resolved production database. The backup account must be able to dump tables, routines, triggers, and events. Verify a backup and restoration to a separate database before enabling automation. Arrange off-server copies and backup retention.

Install locked dependencies in both new clones. Preserve the existing production `.env` and APP_KEY, uploaded files and Laravel storage; copy them into the new API clone during a maintenance window with writers stopped so files cannot be missed. Preserve any frontend environment configuration too. Do not use a development `.env` or regenerate APP_KEY. Preserve the original checkout and service definitions for recovery.

The API repository includes `.github/install-production-services.sh`. Running it as `law` after dependencies, environment, storage, and configuration are prepared switches the three existing systemd user services to the new clones, saves their previous unit files, and restarts them. Run it only as the final reviewed cutover step. It keeps ports 8001/5174 and sets `ETRACES_API_TARGET=http://127.0.0.1:8001` for the frontend. Ensure the user's systemd manager remains available after logout. Apply pending API migrations with a verified database backup during that cutover. Smoke-test login and payment orders before setting `AUTO_DEPLOY_ENABLED=true` in both repositories.

### Routine deployment and recovery

The deploy script checks the correct separate Git clone, clean main branch and matching origin. It refuses local changes or unpushed commits and skips superseded main commits. A server-side lock serializes API and web deployments across the two repositories. Only the exact tested commit is deployed using a fast-forward merge.

API deployment enters maintenance, stops the three services, backs up MySQL and records the previous commit, installs Composer production dependencies, clears framework caches, applies pending migrations and restarts services. Web deployment stops only the frontend, records its previous commit, installs npm dependencies, builds assets and restarts the frontend. Both check API health and the login CSRF endpoint through the proxy.

There is downtime during deployment. Hosting retains the existing Artisan/Vite systemd arrangement; the frontend build is checked, while the existing Vite service continues to serve the app. Web-server/PHP-FPM hosting is a separate change.

Failures after deployment starts leave affected services stopped; API maintenance mode stays enabled. Inspect Actions and server logs, repair the issue, then rerun the main workflow. Never restore a database backup without reviewing newer writes. Database migrations are not automatically rolled back. There is no `migrate:fresh`, seeding, `.env` replacement, or destructive Git reset in this pipeline.
