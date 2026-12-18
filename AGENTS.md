# Repository Guidelines

## Project Structure & Module Organization

IdP Kampus is a Symfony 8.1 application for campus identity and verifiable credential issuance. PHP code lives in `src/`, with controllers, forms, Doctrine entities and repositories, and credential services in their corresponding subdirectories. Symfony configuration lives in `config/`, database migrations in `migrations/`, and development fixtures in `src/DataFixtures/`. Twig views live in `templates/`, with shared components in `templates/_partials/`. TailAdmin JavaScript, Tailwind CSS, and images live in `assets/src/`. PHPUnit tests live in `tests/`.

## Build, Test, and Development Commands

Use PHP 8.4 or later with `pdo_pgsql`, PostgreSQL 16, and Node.js with npm. Run these commands from the repository root.

- `composer install` installs PHP dependencies.
- `docker compose up -d database mailer` starts local PostgreSQL and Mailpit. Set `DATABASE_URL` in `.env.local` before running migrations. Use `docker compose port database 5432` to find the published database port.
- `php bin/console doctrine:migrations:migrate` applies schema migrations.
- `npm --prefix assets ci` installs locked frontend dependencies. Run `npm --prefix assets run build` to generate `public/build/`, including after changing Tailwind classes in Twig templates.
- `php -S 127.0.0.1:8000 -t public` serves the app locally.
- `php bin/phpunit` runs the full test suite.

## Coding Style & Naming Conventions

Follow `.editorconfig` for UTF-8, LF endings, and four-space indentation by default. Compose YAML uses two spaces. Match the existing two-space formatting in TailAdmin sources. Use strict types in PHP, PSR-4 namespaces under `App\`, PascalCase class names, and camelCase methods. Follow existing conventions such as `StudentController`, `StudentType`, and `app_student_index`. The frontend's `npm --prefix assets run sort` script formats `assets/src/` with Prettier.

## Testing Guidelines

PHPUnit 13 discovers tests in `tests/` via `phpunit.dist.xml`. Mirror the source namespace under `App\Tests\` and use names like `DidKeyResolverTest.php` and `testResolvesKnownEd25519Vector()`. Run a focused test with `php bin/phpunit tests/Service/DidKeyResolverTest.php`. The configuration sets no coverage threshold.

## Project Management with GitHub Issues

Track planned features, bugs, and follow-up work in [GitHub Issues for `devsalman/idp-system`](https://github.com/devsalman/idp-system/issues).

- Use one issue for a small, self-contained change. Include the intended outcome, the work in scope, and acceptance criteria that can be verified.
- For larger features, create a tracking issue with the goal and scope. Break the work into issues small enough to implement and review independently, and link each one in the tracking issue's checklist.
- Link each implementation issue back to its tracking issue. Reference prerequisites by issue number, such as `Depends on #3`, so contributors can see what is ready to start.
- Link the implementation issue from the pull request and record verification results or blockers there. Mark the tracking checklist as work is completed and close the tracking issue once its acceptance criteria are met.

## Commit & Pull Request Guidelines

Use short, imperative commit subjects, following history such as `add student and employee create flow`. In pull requests, summarize behavior changes and verification, link relevant issues, flag migration or configuration changes, and include screenshots for visible UI changes.
