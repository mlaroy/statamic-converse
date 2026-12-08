# Developing Converse for Statamic

```bash
composer install
composer test                  # PHPUnit via Testbench
npm install && npm run build   # control panel assets (the built files in public/build are committed)
```

## Working on it in a host site

In a site that pulls the add-on in through a composer path repository, `npm run build` only rebuilds this add-on's `public/build/`. Statamic serves the copy in the site's `public/vendor/statamic-converse/`, which is made once on install. After changing the CP assets, republish it:

```bash
php artisan vendor:publish --tag=statamic-converse --force
```

Otherwise the control panel keeps serving the old build, with no error.
