# Plugin development

The plugin is in `wp-rag-chatbot/`. This directory holds the tooling around it.
PHP runs only inside the [wp-env](https://www.npmjs.com/package/@wordpress/env) containers, so you need Node 22 or later, npm and Docker.

## Set up

Run everything from `plugin/`.

```sh
npm ci
npm run env:start                 # the first run builds the images and takes several minutes
npm run composer -- install       # development tools only; the plugin has no runtime packages
```

| Site | URL |
| --- | --- |
| Development (user `admin`, password `password`) | http://localhost:8888 |
| Tests | http://localhost:8889 |

If a port is taken, change `port` or `testsPort` in `.wp-env.json`. Both sites listen on all network interfaces, so stop them with `npx wp-env stop` when you are on a network you do not trust.

wp-env warns at start that its built-in tests environment is deprecated. The PHP commands below run in its `tests-cli` container.

## Building for WordPress.org

`wp-rag-chatbot/.distignore` lists what never ships. The private zip includes the updater.
WordPress.org forbids custom updaters, so a build for it must also leave out `includes/class-updater.php`
and the `Updater` block in `Plugin::boot()` (the block tolerates the missing class, so removing the file is enough for it to run).
Also leave `WPRAG_UPDATE_URL` out of `readme.txt` there, and add a `Contributors` line with the WordPress.org user name.

## Translations

Regenerate the template after changing any user-facing text:

```sh
npx wp-env run cli --env-cwd=wp-content/plugins/wp-rag-chatbot -- wp i18n make-pot . languages/wp-rag-chatbot.pot --exclude=tests,tests-js,vendor,node_modules
```

## Checks

```sh
npm run test:php                                  # all PHPUnit tests
npm run test:php -- --filter Schema               # tests matching a name
npm run lint:php                                  # WordPress coding standards and PHP 8.1 compatibility
npm run lint:php -- includes/class-schema.php     # one file, relative to the plugin directory
npm run test:js                                   # tests-js/**/*.test.js
node --test tests-js/name.test.js                 # one JavaScript test file
```
