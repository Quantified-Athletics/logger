# Logger

The durable sync backend and coaching web app for the Squirby platform. Coaches and athletes use its web UI;
the other apps sync through its API.

Stack, commands, rules and where things live: [`CLAUDE.md`](CLAUDE.md) and the files it points to.

## Local setup

You need PHP (the version `composer.json` requires), Composer, Node.js and npm.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate --no-interaction
touch database/database.sqlite
php artisan migrate --no-interaction
composer run dev
```

`.env.example` points local development at the SQLite file `database/database.sqlite`; production runs on
MySQL. `composer run dev` starts the server, the queue worker, the log tail and Vite together (the `dev`
script in `composer.json`).

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
