# TeamReporter — бекенд

REST API, черги й планувальник сервісу (Laravel, PHP 8.3, Sanctum, MySQL).
Загальний опис проєкту — у [README](../README.md), розгортання — у
[DEPLOY.md](../DEPLOY.md).

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan serve          # API на http://localhost:8000
php artisan queue:work     # звіти генеруються в черзі
php artisan test           # тести (SQLite в пам'яті)
./vendor/bin/pint          # стиль коду
```
