# SarionOS Module Scaffold Overview

Version: 1.0
Date: 2026-12-19
Status: Published implementation reference
Category: Overview
Audience: Module developers and authorized administrators
Roadmap: DOC-10

## 1. Purpose

The SarionOS module scaffold provides a reusable application foundation
for standalone capability modules.

It establishes common authentication, context resolution, authorization,
navigation, administration and presentation infrastructure.

New modules extend this foundation with their own business capabilities
without duplicating existing platform authorities.

The scaffold is not itself a business-domain application.

## 2. Ownership boundaries

Each capability module owns its own business records and associated
domain rules.

The platform ownership boundaries are:

- Core: identity, authentication, membership, roles and permissions.
- Web: operational services, contexts, sharing, comments, likes and
  public access within its established service boundaries.
- Files: canonical binary ownership.
- Assistant: authoritative AI services.
- Module Support: reusable backend infrastructure.
- Shared UI: reusable presentation and interaction components.

The scaffold does not transfer these responsibilities into individual
capability modules.

Integration with an existing platform service must follow that
service's authoritative contract.

## 3. Runtime foundation

The application uses Laravel 12 with PHP 8.2 or a compatible version
permitted by its Composer dependency constraints.

The frontend uses Blade, Alpine.js, Tailwind CSS and Vite.

The scaffold declares dependencies on SarionOS Module Support and
SarionOS Shared UI.

The development Composer configuration references these packages
through local path repositories with symbolic linking enabled.

Module-specific functionality belongs in the owning application.
Reusable platform behavior belongs in the appropriate shared package.

## 4. Module identity and configuration

Module identity is supplied through the application configuration.

The principal environment configuration keys include:

- SARIONOS_MODULE_KEY
- SARIONOS_MODULE_NAME
- SARIONOS_CORE_URL
- SARIONOS_WEB_URL
- SARIONOS_SELF_URL
- SARIONOS_COOKIE_DOMAIN
- APP_URL
- SESSION_DOMAIN
- SESSION_COOKIE

Each derived module must establish its own identity and deployment
configuration.

Documentation permission keys and folder collection identity derive
from the configured module key.

The documentation implementation requires a valid lowercase
alphanumeric module key with optional hyphen-separated segments.

Actual environment values and credentials are not documentation content.

## 5. Authentication and authorization

Core remains the identity authority.

The scaffold configures a null local user provider rather than
establishing an independent local identity system.

Browser authentication uses the shared Core token verification
middleware registered by the application bootstrap.

Context-aware requests use the existing context resolution,
workspace synchronization, module availability and access middleware.

The generic runtime supports authorized personal and workspace contexts.

A requested context must be validated through Core before the
application treats it as an operational context.

Context selection does not independently grant access to module
resources.

Core access-route rules remain applicable to protected module routes.
Documentation endpoints additionally enforce mandatory documentation
permissions inside their controllers.

## 6. Principal scaffold capabilities

The scaffold provides the foundation for:

- Context-aware dashboard navigation.
- Core authentication callback handling.
- Workspace selection and synchronization.
- Shared application layout and navigation.
- Module system diagnostics.
- Scope-aware operation heartbeat infrastructure.
- Access-route discovery and registration.
- Module-owned technical documentation.

These capabilities are infrastructure for subsequent module development,
not evidence that a particular business-domain workflow is implemented.

## 7. Documentation infrastructure

The documentation library uses version 1.1 of the permanent
SarionOS module documentation standard.

Canonical documents are version-controlled Markdown files maintained
inside the owning repository's docs directory.

Publication requires explicit inclusion in the module controller's
approved catalogue.

The catalogue provides stable document keys, titles, descriptions
and source filenames.

Filesystem discovery does not automatically publish documents.

The documentation controller validates approved keys and source paths,
rejects symbolic-link document candidates and renders Markdown with
raw HTML stripped and unsafe links disabled.

Authorized downloads return the original Markdown source with private,
no-store caching and content-type protection.

The complete reusable documentation page is provided by
the Shared UI component x-so::documentation.page.

Both the library index and standalone reader use this component
inside the existing module application layout.

The shared presentation includes the dashboard header, overview,
Quick Access, context, explorer, search, catalogue, reader and
folder-management controls.

The module supplies its identity, context, approved catalogue,
reader content and authorized action destinations.

Dashboard collapse behavior is shared. Module-specific routes,
authorization, source resolution and persistence remain under
the owning application.

Assistant and Module Template use the same shared page.

Logical folder management uses the reusable Module Support folder
engine and persistence infrastructure.

## 8. Documentation organization and permissions

The initial logical folder structure contains:

- Overview
- Functionality
- Architecture
- Integration
- Administration
- User Guides

Logical placement is independent of the Markdown source filename
and stable document key.

The module owns its documentation placement records.

Read authorization requires the configured module key followed by
the suffix `.documentation.access`.

Organizational management requires both read authorization and the
separate permission with suffix `.documentation-management.access`.

Folder creation, renaming, moving, empty-folder deletion and document
placement use the existing reusable management infrastructure.

Folder placement does not grant document access.

The documentation implementation does not publish documents to a
public Wiki or introduce cross-module documentation access.

## 9. Implementation references

The principal source references are:

- `README.md`
- `composer.json`
- `package.json`
- `config/sarionos.php`
- `bootstrap/app.php`
- `app/Providers/AppServiceProvider.php`
- `app/Http/Middleware/ResolveVisibleContextFromCore.php`
- `app/Http/Middleware/RequireAccessKey.php`
- `app/Http/Controllers/Admin/AccessRouteRegistryController.php`
- `app/Http/Controllers/ModuleSystemCheckController.php`
- `app/Http/Controllers/TechnicalDocumentationController.php`
- `app/Http/Controllers/DocumentationFolderController.php`
- `app/Services/Documentation/DocumentationFolderService.php`
- `database/migrations/2026_12_19_140000_create_documentation_folder_persistence.php`
- `resources/views/documentation/index.blade.php`
- `resources/views/documentation/show.blade.php`
- `resources/js/app.js`
- `routes/web.php`

The authoritative documentation standard is maintained in the
SarionOS Module Support repository at
`docs/sarionos-module-documentation-standard.md`.

## 10. Validation and current limitations

The documentation infrastructure has passed isolated SQLite
persistence and HTTP regression testing.

Recorded validation includes:

- Template combined persistence and HTTP regression: 18 tests,
  296 assertions.
- Isolated native MariaDB validation: 15 tests, 222 assertions.
- Combined persistence and native database proof: 33 tests,
  518 assertions.
- Final Template shared-page regression: 11 tests, 262 assertions.
- Final Assistant shared-page regression: 39 tests, 802 assertions.
- Successful production asset builds for both modules.
- Browser-confirmed shared page visual parity.
- Browser-confirmed Template document placement, reader,
  Markdown download and dashboard collapse.

These regression runs overlap and must not be interpreted as
a cumulative count of distinct tests.

The Template documentation persistence migration was applied
successfully in the development environment.

Core documentation read and management access items were configured.
All eight documentation routes were registered and verified as active
and protected: three read routes and five management routes.

Workspace-context library and reader browser verification passed.

The documentation HTTP tests validate application authorization
with upstream authentication middleware bypassed.

The authorized browser session was verified, but complete browser
authorization coverage across roles and contexts is not established.

One existing logout naming-contract test remains excluded because
its assertion does not reflect the current shared logout delegation.

The exclusion does not establish that the complete regression
suite passes.

The documentation library does not implement the future SarionOS Wiki.

## 11. Maintenance

Derived modules must maintain documentation that reflects their actual
implemented business capabilities and integration boundaries.

Module-specific documentation must progressively cover all six
categories established by the permanent documentation standard.

Material implementation changes require review of affected documents.

Document keys must remain stable across content revisions and
logical folder reorganizations.

Documentation must distinguish implemented, validated, experimental
and planned functionality.

Publication requires explicit catalogue registration, confidentiality
review and applicable release validation.
