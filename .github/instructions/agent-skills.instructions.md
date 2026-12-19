---
applyTo: ".github/skills/**,.claude/skills/**"
---

`.github/skills/` and `.claude/skills/` hold the same skills. Laravel Boost generates both from `boost.json`, one folder for GitHub Copilot and one for Claude Code. Every `php artisan boost:update` deletes and rewrites them, so a hand edit to either folder is lost on the next run.

To change a skill, copy its folder to `.ai/skills/<name>/`, edit it there and run `php artisan boost:update`. Boost puts the `.ai/skills` version in both folders (a symlink where the OS allows one, a copy otherwise). New skills go in `.ai/skills/` the same way. Commit both skill folders together.

`composer update` runs `boost:update`. `composer install` does not.
