---
name: create-skills
description: "Create, edit, or review custom AI agent skills and guidelines in this project using the Agent Skills format. Use when the user asks to create a skill, add a guideline, convert a guideline into a skill, update an existing skill, or follow this project's conventions for SKILL.md frontmatter, progressive disclosure, and the .ai/skills/ and .ai/guidelines/ layout. Also use when deciding whether knowledge belongs in a guideline (always loaded) or a skill (loaded on demand)."
metadata:
  version: "1.0"
---

# Creating Custom AI Skills & Rules

This project uses the [Agent Skills](https://agentskills.io) format for domain-specific AI knowledge. Skills are loaded on-demand; guidelines are loaded upfront.

## Guidelines vs Skills

| | Guidelines | Skills |
|---|---|---|
| Location | `.ai/guidelines/*.md` | `.ai/skills/{name}/SKILL.md` |
| Loaded | Upfront, always present | On-demand, when task matches description |
| Scope | Broad conventions (e.g, coding standards, architecture) | Focused domain knowledge (e.g, testing, permissions, social auth) |

## Creating a Skill

### 1. Directory structure

```text
.ai/skills/{skill-name}/
├── SKILL.md          # Required: YAML frontmatter + metadata + instructions
├── scripts/          # Optional: executable code
├── references/       # Optional: documentation
├── assets/           # Optional: templates, resources
└── ...               # Any additional files or directories
```

### 2. SKILL.md format

```yaml
---
name: skill-name
description: Clear description of what this skill does and when to use it. Include keywords for matching.
metadata:
  version: "1.0"
---
```

Name rules:
- Lowercase letters, numbers, and hyphens only
- Max 64 characters
- Must match the parent directory name

Description rules:
- Max 1024 characters
- Describe both what and when

### 3. Progressive disclosure

Keep SKILL.md under 500 lines. Move detailed reference material to `references/`.

```markdown
See [the reference guide](references/detail.md) for full documentation.
```

More details. See [specification](https://agentskills.io/specification), [best practices](https://agentskills.io/skill-creation/best-practices), [optimizing descriptions](https://agentskills.io/skill-creation/optimizing-descriptions), [using scripts](https://agentskills.io/skill-creation/using-scripts)

## Creating a Guideline

Add `.md` files to `.ai/guidelines/`. Guidelines are loaded upfront, so keep them concise (under 100 lines).

```text
.ai/guidelines/
├── general.md           # Project conventions (tech stack, API, testing, code quality)
└── ...                  # Any additional guidelines
```

## Managing with Boost

Run `php artisan boost:update --discover` to install Boost-provided guidelines and skills and to sync custom `.ai/` skills and guidelines into `AGENTS.md` and `.agents/`. All custom files in `.ai/` are preserved. Keep the `skills` list in `boost.json` in sync with the skills in `.ai/skills/` so the generated copies do not drift.

## Existing Skills

| Skill | Location | Description |
|---|---|---|
| `laravel-attributes` | `.ai/skills/laravel-attributes/` | PHP 8 attributes for Laravel models, jobs, commands, form requests |
| `create-prd` | `.ai/skills/create-prd/` | PRD creation from `docs/prd/template.md` with clarifying questions |
| `manage-adr` | `.ai/skills/manage-adr/` | Architecture Decision Records lifecycle (create, index, supersede) with frontmatter, via `adr:*` artisan commands |
| `create-skills` | `.ai/skills/create-skills/` | Create, edit, or review `.ai/skills/` skills and `.ai/guidelines/` guidelines (this skill) |
| `using-laravel-modules` | `.ai/skills/using-laravel-modules/` | Build features in a module: `module:make`, generators, routes, config, migrations, tests (verbatim from nwidart/laravel-modules) |
| `architecting-laravel-modules` | `.ai/skills/architecting-laravel-modules/` | Module boundaries, contracts and events between modules, breaking cycles (verbatim from nwidart/laravel-modules) |
| `upgrading-laravel-modules` | `.ai/skills/upgrading-laravel-modules/` | Upgrading nwidart/laravel-modules or Laravel, and checking the result (verbatim from nwidart/laravel-modules) |

Use the `skill` tool to load a skill when the task matches its description. List all available skills with the `available_skills` list in the system prompt.
