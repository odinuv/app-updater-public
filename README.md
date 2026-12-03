# app-updater

Automated dependency-upgrade pipeline for Keboola PHP repositories.

`app-updater` is a Symfony console application. Point it at a checked-out repo and it walks that
repo through an ordered pipeline of upgrade steps — coding standard, PHPStan, PHPUnit,
api-bundle, Monolog, Symfony, Doctrine, the `keboola/*` packages, the Datadog tracer, the PHP version
itself, RoadRunner, Infection — running the repo's own build and test commands after each one and
committing every step that changed files.

The pipeline is a **planner–executor** split: each step is deterministic PHP (edit `composer.json`,
run composer/PHPStan/phpcs/Rector, parse the output, decide what to fix) and calls a narrow
single-turn LLM agent only for the fixes that require reading the surrounding code.

## About this copy

This is a public, partially anonymized snapshot of the internal application: the core — pipeline,
steps, agents, GitHub Actions workflows, CI helper scripts, tests — is complete, but a few side
pieces were removed or live elsewhere. These are the known gaps:

- **Ready-made runners** — the `bin/run-*.sh` scripts for most target repositories were removed.
  One survives, `bin/run-flugkräuter-service.sh`, and serves as a template; its pinned commit
  (`abcd1234`), local paths, skeleton path and exported env-var names are placeholders to replace.
- **`fixer-notes.md`** — the maintainer doc of observed LLM failure patterns that slip past
  per-file validation is not included.
- **`docs/superpowers/`** — the per-feature design specs and plans are not included.
  `docs/failed-update-hell.md` (a case study that explains several step designs) is.
- **`keboola/symfony-skeleton`** — the sibling skeleton some steps merge files from is a separate
  checkout, not part of this repository. Clone it locally and pass `--skeleton-path`; steps that
  need it skip without it, exactly as documented below.
- **Target provisioning** — `bin/ci/render-env.sh` reads each target repository's
  `provisioning/ci/update-env.sh` and a Terraform state bucket; that provisioning lives in the
  target repositories and their organisation's infrastructure, not here.
- **Keboola identifiers are kept on purpose** — the `keboola-packages` pipeline step (its name is
  the `--from`/`--only` key), the composer package name `keboola/app-updater`, the
  `keboola/coding-standard` dev dependency and the `TARGET_ORG` default. Renaming them would
  change step names and configs; retarget the pipeline through variables and secrets instead.
- **Skeleton leftovers** — `docs/swagger.yaml`, `config/routes.yaml` and the
  `dev-server` compose service are boilerplate from the service skeleton; this application
  exposes no HTTP API.
- **Runtime data** — `var/upgrade-logs/`, `var/fix-memory/` and run history are gitignored and
  created during runs; the CI restores and uploads them as artifacts.

## Requirements

- PHP 8.4 + Composer on the host (this app runs on the host, not in a container)
- Docker, if the target repo builds in docker-compose — which most Keboola applications do
- A Gemini API key
- The GitHub CLI (`gh`) for the ready-made runners and the CI state restore

## Setup

```shell
composer install
echo 'GEMINI_API_KEY=<your key>' > .env.local
```

`php bin/console list` shows all console commands; the interesting ones are covered below.

## Running an upgrade

```shell
php bin/console app:upgrade --path=/absolute/path/to/repo [options]
```

| Option | Meaning |
|---|---|
| `--path` | **Required.** Absolute path to the repository (or, for a monorepo, to the library subdirectory). |
| `--target-php-version` | e.g. `8.4`. Required by the `php-upgrade` and `php-upgrade-servicing` steps; they skip without it. |
| `--skeleton-path` | Path to a local `keboola/symfony-skeleton` checkout. Supplies the Dockerfile, `.rr.yaml`, `phpunit.xml.dist` and starter PHPStan ignore rules that some steps merge into the target. Optional — steps that need it skip without it. |
| `--build-command` | Overrides the docker build command used by `php-upgrade`. Defaults to the `BUILD_COMMAND` the ReadmeAgent extracted. |
| `--only` | Comma-separated step names to run, e.g. `--only=phpunit,phpunit-notices-fix`. |
| `--from` | Step name to start from; every earlier step is skipped. Mutually exclusive with `--only`. |

Step names are the keys of `StepRegistry::build()` — an unknown `--from` value makes the command
print the full list and exit.

**Point it at a throwaway branch or worktree.** The pipeline commits to whatever branch is checked
out, one commit per step, and several steps revert files with `git checkout`.

### Target repo discovery

Nothing about the target is configured by hand. On startup the command:

1. runs `ReadmeAgent` over the target's `README.md` to extract `COMPOSER_COMMAND` and
   `BUILD_COMMAND` (falling back to a second pass over the git-root compose file and CI workflow
   when the README yields no containerized command, and to `composer` / `composer ci` when that
   fails too);
2. validates both against `ShellCommandPolicy`;
3. if `COMPOSER_COMMAND` is a `docker compose run --rm <service> composer …`, starts one
   long-lived keepalive container and rewrites both commands to `docker exec` against it
   (`DockerComposeRuntime`), then installs the target's dependencies inside it;
4. detects the PHP version (`Dockerfile`, else the `composer.json` `require.php` floor) and
   whether the repo is a library or an application (`composer.json` `type`).

### Ready-made runners

`bin/run-*.sh` drive the pipeline against a specific target repo from a pinned commit in a
throwaway worktree — useful for reproducing a run. In this copy one script survives as the
template (`bin/run-flugkräuter-service.sh`): set the repo path, the pinned commit, target PHP
version and skeleton path, and adjust the exported env-var names to match your target. Runners
are destructive to their own upgrade worktree and prompt before doing so.

## Output

Everything a run produces lands in `var/upgrade-logs/<timestamp>/`:

| File | Contents |
|---|---|
| `<step-name>.log` | One file per step, opened at step start and closed at step end — readable live, and intact up to the crash point if a step is killed. |
| `pipeline.log` | Agent-channel records outside any step. |
| `commands.log` | Every external process the run executed, with timings. |
| `state.json` | A checkpoint per executed step: HEAD before/after, PHPStan baseline hash, fix-memory snapshot, the composer constraint diff the step made, duration. Rewritten atomically, so it stays valid JSON through a crash. |
| `summary.log` | Step statuses and durations, token usage and estimated cost per agent, plus flaky-test, ignored-test (`config/ignored_tests.php`) and `composer outdated` sections, and — when non-empty — lock anomalies (downgrades, transitive majors, Symfony packages behind framework-bundle) and runtime bugs left in the PHPStan baseline. The last two also go into the PR body. Written on success *and* failure. |

`var/fix-memory/{phpstan,phpunit,phpcs}/` accumulates git diffs of successful LLM fixes, keyed by
error identifier, and persists **across runs** — later runs get them as few-shot examples.

### Resuming

A run that halts can be continued: read the last entry in the previous run's `state.json`, check
`git rev-parse HEAD` in the target matches its `commit_after`, and re-run with
`--from <the next step>`.

### Upgrades converge over several runs

One run does not always reach the newest versions, and that is by design. Upgrades depend on each
other in circles — a package's new major needs a newer PHP, and the PHP bump comes later in the
pipeline — so a step that can't resolve its target falls back to what installs today (logged, not
failed) and the **next run** picks it up.

So after a green run, check `summary.log`'s `composer outdated` section: majors still listed there
are usually what the next run will take. Keep re-running until a run makes no further upgrades.

## Running in GitHub Actions

`.github/workflows/upgrade.yml` upgrades one target per run: it picks the least recently
attempted repository in `TARGET_ORG` with the topic `walzwerk` (one unit per repo, or per `libs/*` in a
monorepo), runs `app:upgrade` against a fresh checkout and opens a labelled
(`automated-update`) PR with `app:open-pr`. Runs never overlap (`concurrency: upgrade`). If an
earlier automated PR for the unit is still open, the new PR is stacked on it; enable
**delete branch on merge** on the targets so stacked PRs retarget automatically when their parent
merges.

The console and the job summary show only step names/statuses, JSON outcome lines and URLs; the
full logs and fix-memory are uploaded as plain artifacts (the repository is private).

### Configuration

| Kind | Name | Purpose |
|---|---|---|
| Secret | `GH_TOKEN_TARGETS` | Fine-grained PAT on `TARGET_ORG`: clones targets, pushes branches, opens and labels PRs, reads the PRs' comments |
| Secret | `GH_TOKEN_SELF` | Fine-grained PAT on this repo: pushes the feedback branch and opens the feedback PR |
| Secret | `GEMINI_API_KEY` | LLM agents |
| Secret | `ARTIFACT_KEY` | Passphrase for the feedback workflow's encrypted artifacts |
| Secret | `TERRAFORM_AWS_ACCESS_KEY_ID`, `TERRAFORM_AWS_SECRET_ACCESS_KEY` | Read access to the Terraform state |
| Secret | `TARGET_<UNIT>__<VAR>` | Extra env for one target (below) |
| Secret | `REGISTRY_<UNIT>__URL`, `__USERNAME`, `__PASSWORD` | Optional `docker login` for a target whose compose stack pulls private images |
| Variable | `TF_STATE_BUCKET` | State bucket; the key is `<slug>.tfstate` |
| Variable | `TARGET_PHP_VERSION` | Target PHP version for `php-upgrade` |
| Variable | `TARGET_ORG` | Organisation to scan (default `keboola`) |
| Variable | `RUNNER` | `runs-on` label (default `ubuntu-latest`) |

Anything that cannot come from Terraform is supplied as a repository secret named
`TARGET_<UNIT>__<VAR>`: `<UNIT>` is the unit slug upper-cased with `-` and `.` replaced by `_`
(unit `drachenfunke-service` gives prefix `TARGET_DRACHENFUNKE_SERVICE__`), and the value is
appended to the unit's rendered `.env.local` as a line `<VAR>="<value>"`. Rendering failures are
logged, not fatal: the target's own tests then fail, which is the signal for missing credentials.
`.env.local` is added to the clone's `.git/info/exclude`, so pipeline steps never commit it.

If the target's compose stack pulls a private image, set `REGISTRY_<UNIT>__URL`, `__USERNAME` and
`__PASSWORD` (same `<UNIT>` rule; all three or none). The workflow logs in before the upgrade and
logs out at the end. Use a pull-only account: the upgrade step runs the target's own code.
For an ECR registry (`<account>.dkr.ecr.<region>.amazonaws.com`), `__USERNAME` and `__PASSWORD`
are an IAM access key ID and secret: the workflow exchanges them for ECR's 12-hour login. The IAM
user needs `ecr:GetAuthorizationToken` plus `ecr:BatchGetImage`, `ecr:GetDownloadUrlForLayer` and
`ecr:BatchCheckLayerAvailability` on the pulled repositories.

Secrets are scoped per step: the steps that run target code (env rendering, `app:upgrade`) never
see a GitHub token or `ARTIFACT_KEY`, and the PAT is passed to `git` as a one-off auth header,
never stored in the clone's `.git/config`. Each step maps the token it needs into
`UPDATER_GH_TOKEN`, the one variable the commands read.

Token permissions (fine-grained PATs, both owned by the maintainer, whose name the PRs carry):

- `GH_TOKEN_TARGETS` — resource owner `TARGET_ORG`, the target repos plus `symfony-skeleton`:
  Contents read/write, Pull requests read/write, Issues read/write (labels), Metadata read.
  The organisation may have to approve it.
- `GH_TOKEN_SELF` — resource owner of this repo, this repo only: Contents read/write, Pull requests
  read/write, Metadata read.

### Dispatching

Run the **upgrade** workflow from the Actions tab. Leave `target` empty to let the selector pick,
or give `owner/repo` / `owner/repo:libs/name` to force one. `dry_run` writes the PR body into the
logs instead of pushing and opening a PR. A weekly cron is included, commented out.
`base_ref` (testing) starts the run from a given commit or branch instead of the open-PR chain tip
or default branch, e.g. to replay an upgrade from before a manual one; the PR still targets the
default branch.

### Reading the artifacts

`upgrade-logs` (the run's log dir: per-step logs, `state.json`, `run.json`, `summary.log`),
`fix-memory` and `run-history` are plain; download them from the run page or with
`gh run download <run-id> -n upgrade-logs`. The feedback workflow's artifacts stay encrypted
(`ARTIFACT_KEY=... bin/decrypt-artifact.sh <zip> <dir>`).

The next run restores `fix-memory` from the newest completed run that has one, and `run-history` from that same run when present. Only "no previous run has them" starts fresh; any other restore failure (a `gh` API error, a failed download) fails the restore step without stopping the run, and the state artifacts are uploaded only when the restore step succeeded, so neither an early failure nor a flaky restore replaces them with empty state.

## Feedback loop

`.github/workflows/feedback.yml` reads the human review comments on `automated-update` PRs and
turns them into **general** improvements to app-updater, proposed as a PR against this repository.

- **collect** (`app:feedback-collect`) finds target PRs labelled `automated-update` but not
  `feedback-processed`. A closed PR without human comments is just labelled; a closed PR with
  comments, or an open PR with at least one, becomes a bundle (comments, the PR diff, metadata and
  the target's forbidden terms), uploaded as one encrypted artifact kept for 7 days. At most
  `--max-bundles` (default 5) PRs are bundled per run, one session each; the rest stay unlabelled
  and are picked up by the next run.
- **session**, one bundle at a time: a headless Claude Code session, prompted by
  `instructions/feedback-session.md`, edits app-updater so the *class* of problem the reviewers
  raised does not recur on any repository. It may ignore comments; it never adds steps or fixers
  (it describes a needed one in the PR body instead).
- **guard** (`app:feedback-check`) then judges the change: no target repository, library,
  namespace or class name may appear in an added line or in the session's summary, neither may
  share a run of 60 or more characters (case and whitespace normalised) with a comment, a
  comment's hunk or the reviewed diff's added lines, and
  `.github/`, `bin/`, `var/`, `composer.*`, `StepRegistry`, `.gitattributes`, `.gitmodules` and
  `.claude/` and `.env*` may not be touched; new files must be UTF-8 text (no binaries); changes
  under `src/Step/` and to the quality-gate config (`phpunit.xml.dist`, `phpstan*.neon*`,
  `phpcs.xml.dist`) are flagged in the PR body. `composer ci` must pass too.
  On failure the session gets one retry with the guard report and the CI log tail. Either way the
  session job uploads its result (patch, summary, logs) as an encrypted artifact.
- **publish**, on a fresh runner with two checkouts: all of app-updater's own code runs from a
  `trusted` checkout; the session's patch is applied as data to a separate `work` checkout, after
  `bin/ci/feedback-apply.sh` refuses absolute, `..`, `.git/`, gitignored (e.g. `vendor/`), symlink,
  submodule, rename and binary entries. The guard is re-run on `work` and, if the session's checks passed,
  `app:feedback-open-pr` commits as the `GH_TOKEN_SELF` owner on `feedback/<bundle>-<run id>`
  and opens a PR against the branch the workflow ran on. The PR body links the source PR and the
  comments behind each rule; comments are never quoted. A "new fixer needed" note that passes the
  guard also goes to the job summary, PR or not.
- The source PR is labelled `feedback-processed` whatever the outcome (PR, nothing to change,
  failed checks or guard), so a failing case does not consume budget on every run. It is not
  labelled when the session produced no result (an infrastructure failure), when opening the PR
  failed (the change passed the guards but was not delivered) or the run was cancelled.

**Nothing auto-merges**: every PR is reviewed by a human like any other change. The session's
`composer ci` result is not trusted (it runs in the job that executes session-written code) —
run `composer ci` locally (or in your own CI) before merging. The PR body says the same.

Run **feedback** from the Actions tab. Leave `pr_url` empty to process every eligible PR in
`TARGET_ORG`, or give one target PR URL to process just that one (the label filter is then
ignored, which is handy for testing). To process a PR again, remove its `feedback-processed`
label. A daily cron is included, commented out.

Secrets: `ANTHROPIC_API_KEY` for the session, `GH_TOKEN_TARGETS` (collecting, labelling the source
PR), `GH_TOKEN_SELF` (opening the feedback PR here) and `ARTIFACT_KEY` (artifact encryption); `TARGET_ORG` is honoured as
in the upgrade workflow.

Review comments are untrusted input to an agent that edits code, so the jobs are split by trust.
The session and every piece of code it wrote (via `composer ci`) run only in the **session** job,
which never holds a GitHub token. That job does hold `ANTHROPIC_API_KEY` (and `ARTIFACT_KEY` in its
first steps), and on a hosted runner its code runs with sudo, so it could read those secrets, for
example from the runner worker's memory, and could forge the result it uploads. The **publish**
job holds the GitHub token and never executes session-written code. The PR branch and body are
public the moment `app:feedback-open-pr` pushes, so human review gates **merging**, not
visibility: what keeps target content out of this repository is publish's own run of the
deterministic guards (forbidden identifiers, verbatim overlap with the comments and the reviewed
diff, protected paths, binaries). Narrowing the session
job further (Claude Code's Bash sandbox, or a runner without sudo) is a known follow-up. As with
the upgrade workflow, the console and the job summary carry only counts, `ok=true/false`, URLs and
the guarded fixer note.

## Developing

The app itself is a standard Keboola Symfony service, so the usual commands apply:

```shell
composer ci        # composer validate + phpcs + phpstan + phpunit
composer phpunit
composer phpcbf
```

or inside Docker:

```shell
docker compose run --rm dev composer ci
```

## Layout

| Path | Contents |
|---|---|
| `bin/` | Console frontends (`bin/console`), CI helpers under `bin/ci/` (env rendering, registry login, state restore, artifact encryption, patch application), and one template run script. |
| `src/Command/` | Console commands: `app:upgrade`, `app:select-target`, `app:open-pr`, `app:run-summary`, `app:feedback-collect`, `app:feedback-check`, `app:feedback-open-pr`. |
| `src/Pipeline/` | Step registry, the execution loop, summary rendering. |
| `src/Step/` | One class per pipeline step, plus `StepContext` / `StepResult` / `StepInterface`. |
| `src/Support/` | Shared services: composer/shell/Rector/docker wrappers, `composer.json` and NEON editing, Dockerfile helpers, constraint and shell-command policy, fix memory. |
| `src/Agent/` | The LLM agents (`ReadmeAgent`, `CommitAgent`, `CodeFixerAgent`, `PrDescriptionAgent`). |
| `src/Feedback/` | The feedback collect/check logic: bundles, generality guard, verbatim-overlap check, forbidden terms, safe git helpers. |
| `src/GitHub/` and `src/Http/` | A thin GitHub API client (PRs, comments) with rate-limit retry. |
| `src/Orchestration/` | Target selection between runs, PR-chain resolution, PR body building, run history and artifacts. |
| `src/Log/` | Per-step log handler, token tracking, checkpoints, run report. |
| `src/Roadrunner/`, `src/EventListener/` | The app's own logging plumbing (RoadRunner log handler, Gemini response listener). |
| `config/targets/php.yaml` | The package constraints and composer scripts the pipeline writes into target repos. |
| `config/ephemeral_test_errors.php` | Regexes for transient test failures that are worth a retry. |
| `config/ignored_tests.php` | Known-flaky target tests whose failure never fails a gate. |
| `instructions/` | System prompts for the LLM agents and the feedback session, one Markdown file per prompt (`CodeFixerAgent` loads the matching one per issue). |
| `docs/failed-update-hell.md` | Case study of a manually diagnosed upgrade deadlock — the reasoning behind several step guards. |
| `tests/` | PHPUnit suites mirroring `src/`. |
