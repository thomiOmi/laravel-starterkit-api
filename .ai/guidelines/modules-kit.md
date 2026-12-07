# Modules Kit Conventions

Kit conventions override the generic nwidart Boost guideline when they differ. Use the lowercase `modules/` directory and keep generated modules backend-only, with routes in `routes/V1.php`. The kit ships no listener directories and adds no `withEvents` discovery paths in `bootstrap/app.php`; module `EventServiceProvider` overrides keep the framework email verification listener. For the anatomy and layer rules, follow `.ai/rules/modules-structure.md`.
