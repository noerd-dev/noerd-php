# noerd

[![Total Downloads](https://img.shields.io/packagist/dt/noerd/framework.svg)](https://packagist.org/packages/noerd/framework)
[![Latest Stable Version](https://img.shields.io/packagist/v/noerd/framework.svg)](https://packagist.org/packages/noerd/framework)

**Build business apps and admin panels with Laravel. Describe a record once and get its list, its
form, a REST API and tools for AI assistants.**

<img src="https://noerd.dev/assets/Noerd.gif?v=2" alt="noerd" width="100%">

One PHP class and two short YAML files describe a type of record. noerd turns them into Inertia and
React pages with search, filters, validation and permissions, in a new Laravel project or next to an
existing application. [Read the introduction](https://noerd.dev/docs/introduction)

## Installation

You need PHP 8.5, Laravel 13 and Node.js `^20.19` or `>=22.12`.

```bash
composer require noerd/framework
php artisan noerd:install
```

The installer creates the tables, your admin user and the frontend. Then open `/noerd/apps` and sign
in. [More about the installation](https://noerd.dev/docs/installation)

Next, [create your first app](https://noerd.dev/docs/make-app).

## Documentation

The full documentation is at **[noerd.dev/docs](https://noerd.dev/docs)**. The same pages come with
the package, in [`docs/`](docs/README.md).

## Contributing

Found a bug? Please [open an issue](https://github.com/noerd-dev/noerd-php/issues). To work on noerd
itself, read [`CONTRIBUTING.md`](CONTRIBUTING.md).

## License

noerd is open-source software under the [MIT license](LICENSE).
