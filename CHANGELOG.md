# Changelog

## 2026.12.30.0435 — 2026-12-30

### Fixed
- `TENANCY_STRATEGY` set to `header`, `path` or `query` is named in the log at the first request of each worker. It is not read where a class with `#[AsTenancyLayersProvider]` is found, and this package brings one, which asks the host. A project that counted on the setting served every such request as no tenant's, with no word about it. A class of your own with that attribute can take it from elsewhere, and is asked before the package's. The page "Tenant Context Resolution" shows one.
- A project with a class of its own with `#[AsTenancyLayersProvider]` could get another tenant for the same request in development than in production. Where that class and the package's both named one, the order of the autoloader decided, and an optimized one has another. The project's class is asked first now, then those of other packages, then this package's, which asks the host. The first that names a tenant decides, as does the first that names a locale, an environment or a theme; it was the last one before, also within one class. **Check** a project whose class names a tenant on a host that belongs to another one (with an optimized autoloader the host used to win), and one whose class has two definitions of the same layer: put the one that should win first.

## 2026.12.25.2139 — 2026-12-25

### Security
- A request whose `X-Tenant-ID` names two tenants, the caller's own and the one a trusted gateway added to it, was given a third: `my, acme` opened the tenant `myacme`. It is refused now, as for a tenant that does not exist, and no strategy named after `header` in `TENANCY_STRATEGY` is asked. Let the gateway replace the header, not add to it. Two different values in `X-Environment` count as none.

## 2026.12.22.1750 — 2026-12-22

### Added
- A project can keep its tenants anywhere, a database included, and a site created while the app runs is served on its next request, with no restart. Bind your own `TenantRepositoryInterface` with `#[SatisfiesRepositoryContract]`: the tenant check of every request now asks it. Before, only the scheduler and the per-tenant fan-out did; requests, `tenant:list` and `tenant:run` always read the environment.
  - Implement `TenantHostLookupInterface` on the same class to say which tenant a host belongs to (`tenantIdForHost()`). It is then the only one to say so: a host it does not know has no tenant, and `TENANT_{ID}_DOMAIN`, `TENANCY_BASE_DOMAIN` and `TENANCY_STRATEGY` do not choose one.
  - Your repository replaces the environment's list: `TENANTS` is not read as well. It is asked on every request, so cache in it if you need to.
  - With no repository of your own, nothing changes.
- `TenantDirectory` answers core's `TenantDirectoryInterface` (does a tenant exist, is it active) from the tenant repository, your own one included. A site suspended while its pages are open gets no more live updates: each open stream is closed at its next update. Before, only new requests were refused.

### Changed
- `TenantListCommand` and `TenantRunCommand` take no constructor arguments: they get their services by injection, like every other command.

### Security
- With no `TENANCY_BASE_DOMAIN`, a request with `Host: acme.` (a name with only a trailing dot) opened the tenant `acme`. Now it opens none.
- Two tenants in `TENANTS` whose ids differ only in case (`Clinic,clinic`) read each other's rows on MySQL. Now the first is served and the other is not, and the log names both. Give the second another id. Until then the first gets its `TENANT_CLINIC_*` settings only when it is spelled `clinic`: the name of a variable cannot say which of the two it means. A link built with `TenantUrlResolver` reads the domain for either. The same holds for a tenant repository of your own: do not let it keep such a pair.

### Fixed
- A site that `TENANTS` lists as `suspended` or `deleted` was served all the same once it had a `TENANT_{ID}_*` variable without a status, such as `TENANT_ACME_DOMAIN`. Now the status in `TENANTS` holds, and so does the name; `TENANT_ACME_STATUS` still wins over it. Check `tenant:list` before you update: a site listed as suspended stops being served.
- A site listed with a capital letter (`TENANTS=Clinic`) that has `TENANT_CLINIC_*` settings was listed twice, as `Clinic` and `clinic`, and background work ran twice for it. Now it is one site, found under both spellings and listed as `clinic`, the id its requests have always carried. Work of your own that keeps something under the exact id `Clinic` finds it no longer.
- Background work done once per tenant no longer runs as `default` when every configured tenant is suspended or deleted: it does not run. An install with no tenants configured still gets its one pass.
- A host with a trailing dot (`site.test.`) is the same host as without it. It was served with no tenant. The same goes for a dot in `TENANCY_BASE_DOMAIN` and in a tenant's domain; when two tenants have the two spellings, the one without the dot keeps the host.
- `tenant:run` dispatches `TenantSwitched` when it enters the tenant and when it leaves. From the console it never did: the command was built without the event dispatcher, and the process ended inside the nested command, before the tenant was left.

## 2026.12.11.2245 — 2026-12-11

### Fixed
- A tenant status that is not `active`, `suspended` or `deleted` (for example `TENANT_X_STATUS=inactive`) no longer makes every request of every tenant answer 500. `inactive` and `disabled` mean suspended. Any other value is also read as suspended, and the log names the tenant and the value. In every case that tenant is not served.

## v1.0.5

### Added
- `TenantIdSanitizer` — centralized tenant ID sanitization (M1)
- `EnvReader` — unified environment variable reading utility (M2)
- `LayerStrategyAdapter` — generic adapter replacing boilerplate layer strategy wrappers (H1)
- `TenancyConfiguration` readonly DTO with `fromEnv()` factory (C1)
- `TenantStrategyFactory` and `TenantRepositoryFactory` for cleaner bootstrapping (C1)
- `CoroutineContextStore::swapFallback()` for atomic CLI context switching (C2)
- `TenantSwitched` event dispatched from `TenantRunCommand` (A4)
- Configurable defaults via `TENANCY_DEFAULT_LOCALE` and `TENANCY_DEFAULT_ENVIRONMENT` env vars (H4)
- `PathStrategy::allowOnly()` and `PathStrategy::excludeOnly()` named constructors (U2)
- `TenantErrorResponderInterface` + `DefaultTenantErrorResponder` for customizable error responses (H2)
- `ContextStoreInterface` — contract for context store implementations (A3)
- PHPStan configuration at level 6 (S1)

### Changed
- `HeaderStrategy`, `SubdomainStrategy`, `PathStrategy`, `QueryParamStrategy` now use `TenantIdSanitizer` instead of inline regex
- `TenancyBootstrapper` and `TenancyLayersProvider` now use `EnvReader` instead of manual env reading
- `TenantResolverHandler` delegates error responses to `TenantErrorResponderInterface`
- `TenantRunCommand` uses `swapFallback()` and dispatches `TenantSwitched` events
- `CoroutineContextStore` implements `ContextStoreInterface`
