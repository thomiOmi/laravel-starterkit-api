# Modules Kit Conventions

Kit conventions override the generic nwidart Boost guideline when they differ. Use the lowercase `modules/` directory and keep generated modules backend-only, with routes in `routes/V1.php`. Do not add event auto-discovery with `withEvents` in `bootstrap/app.php`; module listeners are registered explicitly in the module provider. For the anatomy and layer rules, follow `.ai/rules/modules-structure.md`.
