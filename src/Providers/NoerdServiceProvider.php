<?php

declare(strict_types=1);

namespace Noerd\Providers;

use Closure;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Laravel\Octane\Events\RequestReceived;
use Noerd\Commands\AdminCommand;
use Noerd\Commands\ApiTokenCommand;
use Noerd\Commands\AssignAppsToTenantCommand;
use Noerd\Commands\CacheCommand;
use Noerd\Commands\ChannelsCommand;
use Noerd\Commands\ClearCommand;
use Noerd\Commands\DeleteTenantCommand;
use Noerd\Commands\LintCommand;
use Noerd\Commands\MakeActionCommand;
use Noerd\Commands\MakeAppCommand;
use Noerd\Commands\MakeCollectionCommand;
use Noerd\Commands\MakeCustomPageCommand;
use Noerd\Commands\MakeDashboardCommand;
use Noerd\Commands\MakeDialogCommand;
use Noerd\Commands\MakeLookupCommand;
use Noerd\Commands\MakeModuleCommand;
use Noerd\Commands\MakeResourceCommand;
use Noerd\Commands\MakeSettingsCommand;
use Noerd\Commands\MakeTenantCommand;
use Noerd\Commands\MakeThemeCommand;
use Noerd\Commands\NoerdInfoCommand;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Commands\NoerdUpdateAllCommand;
use Noerd\Commands\NoerdUpdateCommand;
use Noerd\Commands\PruneCommand;
use Noerd\Commands\SchemaCommand;
use Noerd\Contracts\CustomAttributeDefinitionsContract;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Contracts\SetupCollectionDefinitionRepositoryContract;
use Noerd\Database\Seeders\NoerdSettingsSeeder;
use Noerd\Enums\OutsideChannels;
use Noerd\Exceptions\NoerdException;
use Noerd\Helpers\AdminLanguages;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\BuiltInFieldTypes;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\ListColumnIntrospection;
use Noerd\Helpers\ListState;
use Noerd\Helpers\Locales;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\RestFeature;
use Noerd\Helpers\RoutePrefix;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\StubPaths;
use Noerd\Helpers\Tenancy;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\TenantUsers;
use Noerd\Http\Frame;
use Noerd\Http\Middleware\HandleInertiaRequests;
use Noerd\Http\PendingScreenRegistration;
use Noerd\Http\Refusal;
use Noerd\Lint\GuardedModelLinter;
use Noerd\Listeners\InitializeTenantSession;
use Noerd\Listeners\RecordLogin;
use Noerd\Middleware\ActionPermissionMiddleware;
use Noerd\Middleware\AppAccessMiddleware;
use Noerd\Middleware\EnsureFeatureEnabled;
use Noerd\Middleware\EnsureTenantMembership;
use Noerd\Middleware\FollowTenantSelection;
use Noerd\Middleware\NoerdAuthenticate;
use Noerd\Middleware\NoerdAuthenticateSession;
use Noerd\Middleware\NoerdRedirectIfAuthenticated;
use Noerd\Middleware\ProfileMiddleware;
use Noerd\Middleware\RefuseImpersonation;
use Noerd\Middleware\ScreenAccessMiddleware;
use Noerd\Middleware\SetSecurityHeaders;
use Noerd\Middleware\SetupMiddleware;
use Noerd\Middleware\SetUserLocale;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdUser;
use Noerd\Navigation\SetupCollectionsNavigationProvider;
use Noerd\Repositories\YamlSetupCollectionDefinitionRepository;
use Noerd\Resources\Api\MembershipTokens;
use Noerd\Resources\Core\NoerdUserResource;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Definition\TableFields;
use Noerd\Resources\RecordAnswer;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\ActionPermissionRegistryService;
use Noerd\Services\BrandService;
use Noerd\Services\ChannelCatalogService;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Services\DemoSeederRegistryService;
use Noerd\Services\DynamicNavigationRegistryService;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\ImpersonationService;
use Noerd\Services\LinterRegistryService;
use Noerd\Services\ListCellRendererRegistryService;
use Noerd\Services\NavigationService;
use Noerd\Services\NoerdUserAccountService;
use Noerd\Services\NoerdUserProviderService;
use Noerd\Services\NullCustomAttributeDefinitionsService;
use Noerd\Services\NullMediaResolverService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\PositionTableRegistryService;
use Noerd\Services\ProfileRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\RelationTitleResolverService;
use Noerd\Services\RequestStateService;
use Noerd\Services\ResourceContextService;
use Noerd\Services\ScreenResolverService;
use Noerd\Services\SetupCollectionService;
use Noerd\Services\SignInBlockerRegistryService;
use Noerd\Services\TenantContextService;
use Noerd\Services\TenantDeletionService;
use Noerd\Services\ThemeRegistryService;
use Noerd\Services\YamlSchemaService;
use Noerd\Settings\SettingsRegistry;
use Noerd\Settings\SystemSettingsDefinition;
use Noerd\Shell\ShellRegistry;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class NoerdServiceProvider extends ServiceProvider
{
    public const JOB_TENANT_KEY = 'noerd_tenant_id';

    public const JOB_SYSTEM_KEY = 'noerd_system';

    /**
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        ActionPermissionRegistryService::class => ActionPermissionRegistryService::class,
        ProfileRegistryService::class => ProfileRegistryService::class,
        SignInBlockerRegistryService::class => SignInBlockerRegistryService::class,
        LinterRegistryService::class => LinterRegistryService::class,
        TenantDeletionService::class => TenantDeletionService::class,
        DynamicNavigationRegistryService::class => DynamicNavigationRegistryService::class,
        FieldTypeRegistryService::class => FieldTypeRegistryService::class,
        RelationFieldRegistryService::class => RelationFieldRegistryService::class,
        ListCellRendererRegistryService::class => ListCellRendererRegistryService::class,
        ThemeRegistryService::class => ThemeRegistryService::class,
        PicklistRegistryService::class => PicklistRegistryService::class,
        DemoSeederRegistryService::class => DemoSeederRegistryService::class,
        PositionTableRegistryService::class => PositionTableRegistryService::class,
        ResourceRegistry::class => ResourceRegistry::class,
        ChannelCatalogService::class => ChannelCatalogService::class,
        BrandService::class => BrandService::class,
        ShellRegistry::class => ShellRegistry::class,
        FeatureRegistryService::class => FeatureRegistryService::class,
        YamlSchemaService::class => YamlSchemaService::class,
    ];

    public function register(): void
    {
        // Module defaults let noerd.* resolve even without a host config/noerd.php.
        $this->mergeConfigFrom(__DIR__ . '/../../config/noerd.php', 'noerd');

        $this->registerNoerdGuard();

        // In register(): a module's provider may boot and load its routes before this one.
        $this->registerScreenRoutes();

        $this->app->singletonIf(ResourceDirectory::class);
        $this->app->singletonIf(SettingsRegistry::class);
        $this->callAfterResolving(SettingsRegistry::class, fn(SettingsRegistry $settings) => $settings->register('system', SystemSettingsDefinition::class));
        $this->callAfterResolving(ResourceDirectory::class, fn(ResourceDirectory $directory) => $directory->addNamespace('Noerd\\Resources\\Core'));
        $this->callAfterResolving(LinterRegistryService::class, fn(LinterRegistryService $linters) => $linters->register(GuardedModelLinter::class));
        $this->optimizes(optimize: 'noerd:cache', clear: 'noerd:clear', key: 'noerd');

        // Holds the initial password of the account it created last (read once).
        $this->app->scoped(NoerdUserAccountService::class);

        $this->app->scoped(RecordAnswer::class);
        $this->app->scoped(RelationTitleResolverService::class);
        $this->app->scoped(RequestStateService::class);
        $this->app->scoped(ResourceContextService::class);
        $this->app->scoped(TenantContextService::class);
        $this->app->singletonIf(MediaResolverContract::class, NullMediaResolverService::class);
        $this->app->singletonIf(CustomAttributeDefinitionsContract::class, NullCustomAttributeDefinitionsService::class);

        $this->app->singleton(SetupCollectionDefinitionRepositoryContract::class, fn(): YamlSetupCollectionDefinitionRepository => new YamlSetupCollectionDefinitionRepository(
            AppConfigsPath::setupCollections(),
        ));

        $this->app->scoped(SetupCollectionService::class, fn($app) => new SetupCollectionService(
            $app->make(SetupCollectionDefinitionRepositoryContract::class),
        ));

        $this->app->scoped(NavigationService::class);
    }

    public function boot(): void
    {
        DB::listen(RequestStateService::forgetAfterWrite(...));
        Event::listen(TransactionRolledBack::class, RequestStateService::forgetRemembered(...));
        // The pages live in @noerd/react, so a test cannot look for their files.
        if ($this->app->runningUnitTests()) {
            config(['inertia.testing.ensure_pages_exist' => false]);
        }

        $this->app->make(DemoSeederRegistryService::class)->add([NoerdSettingsSeeder::class], 'noerd/framework');

        // StaticConfigHelper's memos are statics that outlive the app inside one Pest process.
        $this->app->booted(function (): void {
            $this->flushRequestState();
            // A fresh app in a test process may point at another database with the same table names.
            SchemaColumnCache::clear();
            ListColumnIntrospection::clear();
            TableFields::forget();
        });

        Event::listen(MigrationsEnded::class, function (): void {
            SchemaColumnCache::clear();
            ListColumnIntrospection::clear();
            TableFields::forget();
        });

        // Under Octane booted() fires once per worker: reset the render-time statics per request.
        if (class_exists(RequestReceived::class)) {
            Event::listen(RequestReceived::class, fn() => $this->flushRequestState());
        }

        $this->bootResources();
        $this->bootUserProvider();
        $this->bootEventListeners();
        $this->bootRouting();
        $this->bootErrorPages();
        $this->bootRefusals($this->app->make(ExceptionHandler::class));
        $this->bootRegistries();
        BuiltInFieldTypes::register($this->app->make(FieldTypeRegistryService::class));

        $this->bootConsole();
    }

    private static function isNoerdRoute(Request $request): bool
    {
        $middleware = $request->route()?->gatherMiddleware() ?? [];

        return array_intersect($middleware, ['noerd', 'noerd-auth', 'noerd-guest']) !== []
            || RoutePrefix::owns($request->path());
    }

    /**
     * The `respond()` callback the host gave its exception handler before Inertia's replaced it.
     */
    private static function previousExceptionResponder(ExceptionHandler $handler): ?Closure
    {
        if (! $handler instanceof Handler) {
            return null;
        }

        $callback = (fn(): mixed => $this->finalizeResponseCallback)->call($handler);

        return is_callable($callback) ? Closure::fromCallable($callback) : null;
    }

    /**
     * Never resolves the noerd guard: a remember cookie on a host route would sign the person in.
     *
     * @return array<string, int|true>
     */
    private static function jobContext(): array
    {
        if (TenantContextService::isSystem()) {
            return [self::JOB_SYSTEM_KEY => true];
        }

        $tenantId = TenantContextService::current() ?? (NoerdAuth::guard()->hasUser() ? TenantHelper::getSelectedTenantId() : null);

        return $tenantId === null ? [] : [self::JOB_TENANT_KEY => $tenantId];
    }

    private function bootResources(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'noerd');
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'noerd');
        $this->loadJsonTranslationsFrom(__DIR__ . '/../../resources/lang');

        ResourceChannelLimits::registerApiLimiter();
        MembershipTokens::register();
        $this->loadRoutesFrom(__DIR__ . '/../../routes/noerd-resources-api.php');
        $this->loadRoutesFrom(__DIR__ . '/../../routes/noerd-routes.php');

        foreach (glob(__DIR__ . '/../../routes/noerd-*-routes.php') ?: [] as $routes) {
            $this->loadRoutesFrom($routes);
        }
    }

    private function bootEventListeners(): void
    {
        // First, so the listeners below see no impersonation of whoever used the session before.
        Event::listen(Login::class, ImpersonationService::forgetOnLogin(...));
        Event::listen(Login::class, InitializeTenantSession::class);
        Event::listen(Authenticated::class, InitializeTenantSession::class);
        Event::listen(Login::class, RecordLogin::class);
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->guard === NoerdAuth::guardName()) {
                ListState::forget();
            }
        });

        // Appended when termination starts, so dispatchAfterResponse() jobs still run in the request's tenant; Octane ends a clone, not `$this->app`.
        $this->app->terminating(function (Application $app): void {
            $app->terminating(fn() => TenantContextService::reset());
        });

        Queue::createPayloadUsing(fn(): array => self::jobContext());
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $payload = $event->job->payload();
            $tenantId = $payload[self::JOB_TENANT_KEY] ?? null;
            TenantContextService::enterJob(spl_object_id($event->job), is_numeric($tenantId) ? (int) $tenantId : null, ($payload[self::JOB_SYSTEM_KEY] ?? false) === true);
        });
        // A failing sync job raises both JobExceptionOccurred and JobFailed: leave its frame only once.
        Event::listen(
            [JobProcessed::class, JobFailed::class, JobExceptionOccurred::class],
            fn(JobProcessed|JobFailed|JobExceptionOccurred $event) => TenantContextService::leaveJob(spl_object_id($event->job)),
        );
    }

    private function bootRouting(): void
    {
        $router = $this->app['router'];
        // The noerd subclasses pin redirects to noerd's routes, so the host's auth/guest aliases never apply.
        $router->middlewareGroup('noerd', ['web', SetSecurityHeaders::class, AddLinkHeadersForPreloadedAssets::class, NoerdAuthenticate::class . ':' . NoerdAuth::guardName(), NoerdAuthenticateSession::class, EnsureTenantMembership::class, SetUserLocale::class, FollowTenantSelection::class, HandleInertiaRequests::class]);
        // Signed in, but not necessarily a member of a tenant (logout, the no-tenant page).
        $router->middlewareGroup('noerd-auth', ['web', SetSecurityHeaders::class, AddLinkHeadersForPreloadedAssets::class, NoerdAuthenticate::class . ':' . NoerdAuth::guardName(), NoerdAuthenticateSession::class, SetUserLocale::class, HandleInertiaRequests::class]);
        $router->middlewareGroup('noerd-guest', ['web', SetSecurityHeaders::class, AddLinkHeadersForPreloadedAssets::class, NoerdRedirectIfAuthenticated::class . ':' . NoerdAuth::guardName(), SetUserLocale::class, HandleInertiaRequests::class]);
        $router->aliasMiddleware('noerd.setup', SetupMiddleware::class);
        $router->aliasMiddleware('noerd.profile', ProfileMiddleware::class);
        $router->aliasMiddleware(RefuseImpersonation::ALIAS, RefuseImpersonation::class);
        $router->aliasMiddleware(EnsureFeatureEnabled::ALIAS, EnsureFeatureEnabled::class);
        $router->aliasMiddleware('noerd.app', AppAccessMiddleware::class);
        $router->aliasMiddleware(ScreenAccessMiddleware::ALIAS, ScreenAccessMiddleware::class);
        $router->aliasMiddleware('noerd.action', ActionPermissionMiddleware::class);
    }

    /**
     * Register `Route::noerd($uri, $class)`: the routes of a resource, settings, dashboard, custom page or standalone dialog class.
     */
    private function registerScreenRoutes(): void
    {
        $this->app->singletonIf(CustomPageDirectoryService::class);

        Router::macro('noerd', function (string $uri, string $class): PendingScreenRegistration {
            /** @var Router $this */
            return new PendingScreenRegistration($this, $uri, app(ScreenResolverService::class)->ofClass($class));
        });

        Route::macro('outsideChannels', function (OutsideChannels $reason): Route {
            /** @var Route $this */
            return $this->metadata($reason->metadata());
        });
    }

    /**
     * Every refusal of a frame or a JSON call of the noerd area answers `Refusal`; a full page gets a refused write flashed.
     */
    private function bootRefusals(ExceptionHandler $handler): void
    {
        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(function (Throwable $exception, Request $request): JsonResponse|RedirectResponse|null {
            $original = $exception instanceof HttpExceptionInterface && $exception->getPrevious() !== null ? $exception->getPrevious() : $exception;

            if (Frame::active($request) || ($request->expectsJson() && ($original instanceof ResourceRefusedException || self::isNoerdRoute($request)))) {
                return Refusal::of($original)?->response();
            }

            if (! $original instanceof ResourceRefusedException) {
                return null;
            }

            Inertia::flash('error', $original->getMessage());

            return back();
        });
    }

    /**
     * Render errors of the noerd area as Inertia pages inside the shell.
     */
    private function bootErrorPages(): void
    {
        $previous = self::previousExceptionResponder($this->app->make(ExceptionHandler::class));

        Inertia::handleExceptionsUsing(function (ExceptionResponse $response) use ($previous): ExceptionResponse|SymfonyResponse|null {
            $request = request();

            if (! in_array($response->statusCode(), [403, 404, 419, 500, 503], true)
                || ($response->statusCode() >= 500 && config('app.debug'))
                || $request->expectsJson()
                || Frame::active($request)
                // The client answers an expired token itself and keeps what was entered.
                || ($response->statusCode() === 419 && $request->hasHeader('X-Inertia'))
                || ! self::isNoerdRoute($request)) {
                return $previous === null ? null : $previous($response->response, $response->exception, $request);
            }

            $reason = $response->exception instanceof NoerdException ? $response->exception->viewData() : [];

            return $response
                ->render('noerd/Error', ['status' => $response->statusCode(), ...$reason])
                ->usingMiddleware(HandleInertiaRequests::class)
                ->withSharedData();
        });
    }

    private function bootRegistries(): void
    {
        $this->app->make(DynamicNavigationRegistryService::class)
            ->register($this->app->make(SetupCollectionsNavigationProvider::class));

        $picklists = $this->app->make(PicklistRegistryService::class);
        $picklists->register(TenantUsers::PICKLIST, TenantUsers::options(...));
        $picklists->register(NoerdUserResource::TENANT_OPTIONS, fn(): array => NoerdUserResource::tenantOptions());
        $picklists->register(AdminLanguages::PICKLIST, AdminLanguages::options(...));
        $picklists->register(NoerdLanguage::ACTIVE_OPTIONS, fn(): array => NoerdLanguage::activeOptions());

        $picklists->register('currencies', fn(): array => CurrencyHelper::options());
        $picklists->register('formatLocales', fn(): array => Locales::options());
        $picklists->register('userLanguages', fn(): array => NoerdSettings::userLanguageOptions());

        $features = $this->app->make(FeatureRegistryService::class);
        $features->register('multipleTenants', Tenancy::multiple(...));
        $features->register('accountDeletion', NoerdAuth::accountDeletionEnabled(...));
        $features->register(RestFeature::NAME, RestFeature::enabled(...));

        // resources/themes.json is a copy of the manifest @noerd/react ships.
        $this->app->make(ThemeRegistryService::class)->registerManifest(__DIR__ . '/../../resources/themes.json');
    }

    private function bootConsole(): void
    {
        // Publish only in the console: a web request must never write to public/.
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../public' => public_path('vendor/noerd'),
            ], 'noerd-assets');

            $this->publishes([
                __DIR__ . '/../../config/noerd.php' => config_path('noerd.php'),
            ], 'noerd-config');

            $this->publishes([
                StubPaths::coreDirectory() => base_path('stubs/noerd'),
            ], 'noerd-stubs');

            $this->commands([
                AdminCommand::class,
                NoerdInfoCommand::class,
                LintCommand::class,
                CacheCommand::class,
                ClearCommand::class,
                PruneCommand::class,
                NoerdInstallCommand::class,
                NoerdUpdateCommand::class,
                NoerdUpdateAllCommand::class,
                MakeAppCommand::class,
                AssignAppsToTenantCommand::class,
                MakeModuleCommand::class,
                MakeResourceCommand::class,
                MakeCustomPageCommand::class,
                MakeDashboardCommand::class,
                MakeDialogCommand::class,
                MakeActionCommand::class,
                MakeLookupCommand::class,
                MakeSettingsCommand::class,
                SchemaCommand::class,
                MakeCollectionCommand::class,
                MakeThemeCommand::class,
                ApiTokenCommand::class,
                ChannelsCommand::class,
                MakeTenantCommand::class,
                DeleteTenantCommand::class,
            ]);
        }
    }

    /**
     * Drop the remaining PHP statics; the schema column cache deliberately survives.
     */
    private function flushRequestState(): void
    {
        StaticConfigHelper::flushRuntimeCaches();
        CurrencyHelper::clearCache();
        $this->app->make(ThemeRegistryService::class)->clearCache();
    }

    /**
     * A "remember me" cookie signs nobody in while the password login is off.
     */
    private function bootUserProvider(): void
    {
        $this->app['auth']->provider(
            NoerdUserProviderService::DRIVER,
            fn($app, array $config): NoerdUserProviderService => new NoerdUserProviderService($app['hash'], $config['model']),
        );
    }

    /**
     * Register noerd's guard, user provider and password broker at runtime; keys the host defines win.
     */
    private function registerNoerdGuard(): void
    {
        $guard = NoerdAuth::guardName();
        $provider = NoerdAuth::providerName();
        $broker = NoerdAuth::brokerName();

        if (config("auth.guards.{$guard}") === null) {
            config(["auth.guards.{$guard}" => [
                'driver' => 'session',
                'provider' => $provider,
            ]]);
        }

        if (config("auth.providers.{$provider}") === null) {
            config(["auth.providers.{$provider}" => [
                'driver' => NoerdUserProviderService::DRIVER,
                'model' => NoerdUser::class,
            ]]);
        }

        if (config("auth.passwords.{$broker}") === null) {
            config(["auth.passwords.{$broker}" => [
                'provider' => $provider,
                'table' => 'password_reset_tokens',
                'expire' => 60,
                'throttle' => 60,
            ]]);
        }
    }
}
