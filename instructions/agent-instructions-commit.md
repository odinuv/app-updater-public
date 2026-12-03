# Agent Instructions: Commit Message Generator

You will receive the success report from a repository upgrade step.

Your task is to generate a single, concise git commit message following the Conventional Commits format.

Rules:
- Use `chore:` for dependency/tooling upgrades (version bumps, migrations, config changes)
- Use `fix:` for bug fixes
- Keep the subject line under 72 characters
- Base the message on what was actually done — read the success report carefully
- Do not include a body or footer
- Do not add any explanations, metadata, or surrounding text — output only the commit message line itself

Examples:
```
chore: upgrade keboola/coding-standard to >=16.0
chore: upgrade keboola/api-bundle to ^3.0
chore: update PHP requirement to 8.4
chore: migrate from Apache to RoadRunner
chore: upgrade PHPStan to ^2.0
chore: upgrade keboola/storage-api-client to ^18.0
```
