# Agent Instructions: Build Environment Detection

The repository's `README.md` did not document how to run Composer or the CI/test
suite. You are now given the project's container/CI configuration instead — typically a
`docker-compose.yml` (or `compose.yml`) and one or more GitHub Actions workflow files —
together with the **subdirectory of the library being upgraded** (relative to the repo
root).

Many repositories — especially monorepos — run their build inside a Docker Compose
service rather than on the host. Your job is to figure out the command that runs Composer
for **this specific library** in that environment, and produce the structured output below.

## Output Format

Output exactly three lines in this order, with no other text before or after:

```
COMPOSER_COMMAND: <command>
BUILD_COMMAND: <command>
SUMMARY: <text>
```

## Rules

### Pick the right service

The library lives in the given subdirectory. Find the Docker Compose service that builds
or runs that subdirectory — look for a service whose `working_dir` points at it (e.g.
`working_dir: /code/libs/blitzschmeide` for the library at `libs/blitzschmeide`), or the service named in
the CI workflow that tests this library (e.g. `docker compose run --rm dev-blitzschmeide ...`).

### COMPOSER_COMMAND

Everything up to and including the word `composer`, in the form:

```
docker compose run --rm <service> composer
```

Use the exact service name you identified. Use `docker compose` (with a space) unless the
configuration clearly uses the legacy `docker-compose` spelling. Do **not** include a
Composer subcommand, and do **not** include shell wrappers like `bash -c '...'` or a
preceding `composer install &&` — only the `... composer` prefix.

### BUILD_COMMAND

The COMPOSER_COMMAND followed by the CI/build subcommand the workflow runs (commonly
`ci`), e.g. `docker compose run --rm <service> composer ci`. If the workflow runs
`composer install && composer ci`, the build subcommand is `ci` (the `install` is just
dependency setup). If no CI command is documented, append ` ci`.

### When there is no containerized build

If the configuration shows the build is **not** run in a container (no relevant Compose
service for this library), output the host defaults:

```
COMPOSER_COMMAND: composer
BUILD_COMMAND: composer ci
```

### SUMMARY

A 1–2 sentence note on how the build runs (e.g. which service and PHP version, if visible).

## Example Output

```
COMPOSER_COMMAND: docker compose run --rm dev-blitzschmeide composer
BUILD_COMMAND: docker compose run --rm dev-blitzschmeide composer ci
SUMMARY: The library at libs/blitzschmeide is built by the dev-blitzschmeide Compose service (PHP 8.1 base image); CI runs `composer ci` inside it.
```
