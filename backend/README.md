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


## Secure production Owner bootstrap

The generic `DatabaseSeeder` creates only canonical roles and permissions. It does not create demo accounts or a default Owner.

For a first production deployment, perform the bootstrap in a restricted deployment job **before starting application workers**:

1. Inject `OWNER_SEED_NAME`, `OWNER_SEED_EMAIL`, and `OWNER_SEED_PASSWORD` from the deployment secret manager into that job only. Never put real values in Git, `.env.example`, build arguments, or logs.
2. Clear any previously cached configuration, then seed canonical reference data:
   ```bash
   php artisan config:clear
   php artisan db:seed --class=DatabaseSeeder --force
   ```
3. Run the Owner seeder with the three secret variables available only to this command:
   ```bash
   OWNER_SEED_NAME="$OWNER_SEED_NAME" \
   OWNER_SEED_EMAIL="$OWNER_SEED_EMAIL" \
   OWNER_SEED_PASSWORD="$OWNER_SEED_PASSWORD" \
   php artisan db:seed --class=OwnerSeeder --force
   ```
4. Remove the bootstrap variables from the deployment job environment and secret injection scope. Only then build the normal runtime configuration cache:
   ```bash
   unset OWNER_SEED_NAME OWNER_SEED_EMAIL OWNER_SEED_PASSWORD
   php artisan config:cache
   ```
5. Confirm the Owner can sign in through the normal authentication flow, then revoke/remove the one-time bootstrap secret from the deployment secret manager.

Do not run the Owner seeder as part of routine deployments. It intentionally refuses missing/invalid bootstrap values, never resets an existing Owner password, and never promotes an existing non-Owner account. The password must be 16–72 bytes because the configured password has to fit the bcrypt input limit.
