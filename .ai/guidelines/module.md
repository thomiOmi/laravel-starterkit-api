# Laravel Modules

The bundled nwidart Boost guideline is generic and describes the package defaults. Kit conventions in ADR-0029 (lowercase `modules/` and the route contract) and ADR-0045 (public seams and `requires`) take precedence when they differ. This file is project-owned and survives `boost:update`.

- Laravel Modules is a package for managing large Laravel applications using a modular architecture.
- Each module is an independent unit with its own controllers, models, views, routes, migrations, and configuration.
- Use `module:make ModuleName` to scaffold a new module. Modules live in the `Modules/` directory by default.
- Module namespaces follow the pattern `Modules\ModuleName` (e.g. `Modules\Blog\Http\Controllers\BlogController`).
- Always place module-specific logic inside the module directory, not in the application's `app/` folder.
