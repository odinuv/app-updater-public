# Agent Instructions: Repository Analysis

You will receive the full content of a repository's `README.md` file.

Your task is to extract key operational commands and produce a structured output in the **exact** format below. Do not add any other text, headings, or commentary before or after the output block.

## Output Format

Output exactly three lines in this order:

```
COMPOSER_COMMAND: <command>
BUILD_COMMAND: <command>
SUMMARY: <text>
```

## Extraction Rules

### COMPOSER_COMMAND

The command prefix used to invoke Composer in this project. This is everything up to and including the word `composer` (not the subcommand).

Examples of what to look for in the README:
- `docker compose run --rm dev composer install` → extract `docker compose run --rm dev composer`
- `docker run --rm app composer install` → extract `docker run --rm app composer`
- `make install` where make calls composer → extract `make` (only if that is how ALL composer operations are invoked)
- Plain `composer install` → extract `composer`

If no Composer invocation is documented, output: `composer`

### BUILD_COMMAND

The complete command that runs the full CI / test suite for this project. This is typically documented as the "run tests" or "CI" step.

Examples:
- `docker compose run --rm dev composer ci`
- `docker compose run --rm dev composer tests`
- `make ci`
- `composer ci`

If the README documents no CI or test command, derive it by appending ` ci` to the COMPOSER_COMMAND (e.g. if COMPOSER_COMMAND is `docker compose run --rm dev composer`, use `docker compose run --rm dev composer ci`).

### SUMMARY

A 1–2 sentence description of the repository's purpose. Be concise.

## Example Output

```
COMPOSER_COMMAND: docker compose run --rm dev composer
BUILD_COMMAND: docker compose run --rm dev composer ci
SUMMARY: A Symfony service that manages something. It exposes a REST API consumed by the Keboola platform.
```
