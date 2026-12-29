# CLAUDE.md

## What this is
SecureNotesMcp (`securenotes`, `thevoscache/mcp-suite-secure-notes-mcp`): encrypted notes in projects and spaces (a
keyring, vaults per container, links between projects and spaces), with an MCP server, a dashboard, a TUI per project
or space and a CLI on one service. The notes side of mdvrc-v2 (`~/project/mdv/mdvrc-v2`, read-only reference) as a
tool of its own. A sub-project of the mcp-suite workspace (`../../`, `theVosCache/mcp-suite-workspace`). Read its
design `../../docs/secure-notes/plan/secure_notes.md` (the user's decisions) and its build plan `../../docs/secure-notes/build_plan/secure_notes/`
(phases, start requirements, validation points). The service API is in `service_api_v3.md` in
`../../docs/secure-notes/build_plan/secure_notes_tui_parity/`; read both before working here. The
suite's rules are in `../../docs/code_standards.md` and `../../docs/design_choices.md`.

## Working rules (from the user)
- Commit and push only when asked. Conventional Commit messages.
- One branch per build plan phase, off `master`, with a pull request into `master`; merged only after it was
  reviewed and approved by someone who did not write it (user, 2026-12-27).
- Short, plain answers. Say what was verified and what was not.
- No secrets in config files, docs, logs, answers or events. No password, recovery key or key in an answer, an event,
  a log line or a test's output; no note text in an event or a log line.
- The stdout of `securenotes mcp` is the MCP protocol: nothing else is written there. Tool arguments and results are
  never logged.
- Tests never use a real hardware key (a fake FIDO2 runner), never reach the network (`Http::preventStrayRequests()`),
  and run in a temporary home with a cheap KDF.

## Commands
- `./vendor/bin/pest` and `composer check` (Pint, Larastan level 8, Rector dry-run) must pass before anything is
  reported as done. CI runs both on PHP 8.3, 8.4 and 8.5.
- `./vendor/bin/pint` formats; `./vendor/bin/rector` applies Rector's changes (never in CI).
- `php securenotes build` builds the PHAR: `X.Y.Z` on a clean checkout of that version tag, else the next patch as
  `X.Y.Z-dev`.
- A checkout's `php securenotes setup` writes the checkout's own `.env`; tests run setup in-process.

## Layout
Laravel Zero's own folders stay where they are: `app/Commands` (every command), `app/Console`, `app/Providers`. The
tool's code is under `app/SecureNotes` (user, 2026-12-18; the suite's layout in `../../docs/code_standards.md`); the
tests mirror it (`tests/Feature/SecureNotes`; the command tests, `tests/Support` and the strict-types test stay).
```
app/SecureNotes/
  SecureNotes.php  who the tool is (`Tool`), for the packages
  Server/       the background service (`serve:start`): state, API methods (`Methods/`), viewer codes and access tokens
                (`Access/`), the call log and service log (`Logs/`)
  Mcp/          the MCP server (`securenotes mcp`): the session, the tool list, the tools (`Tools/`)
  Tui/          the dashboard (`Dashboard/`), the project and space viewers (`Viewer/`), opening a viewer from the
                dashboard (`Launch/`), what their lock screens share (`Lock/`), shared screen data and backend
  Client/       the client half of unlocking and keyring changes (the password stays in the client's process)
  Crypto/       CryptoService (all libsodium calls), vaults (`Vault/`), the keyring (`Keyring/`), unlock records and
                FIDO2 (`Unlock/`), the sealed handover (`Handover/`)
  Containers/   projects and spaces: store, sessions, keys, keypairs
  Actions/      what changes containers, the keyring and hardware keys
  Notes/        notes and tables, review, checks
  Projects/     project info and AI requests to change it
  Templates/    project templates
  Lifecycle/    hooks into the common package: setup and after-update
  Data/ Enums/ Exceptions/ Support/   shared types and helpers
```
Open (user): where the `laravel/mcp` classes go (`app/Mcp/Servers` or `app/SecureNotes/Mcp/`); they are in
`app/SecureNotes/Mcp/` until that is decided.

## Conventions
- PHP 8.3 to 8.5: `config.platform.php` is 8.3.0; no 8.4-only language features. `declare(strict_types=1)` in every
  file (a test checks it). Classes are `final` unless they are meant to be extended.
- `laravel/mcp` is the only MCP library; what it lacks is added on top of it.
- Shared parts come from the packages (`thevoscache/mcp-suite-common`, `-service`, `-tui`), never copied. Their
  providers are listed in `config/app.php`. The crypto (keyring, vaults, FIDO2) belongs to this tool.
- All cryptography through libsodium, in one short class; nothing implemented by hand.
- No launchd agent: the first command or MCP call starts the service (`ServiceClient`), and it keeps running.
- Tests: every test gets its own home (`$this->home`, `SECURENOTES_HOME`, under `/tmp` so socket paths stay
  short); setup counts as done and the KDF is cheap (`phpunit.xml.dist`). Real processes through
  `Tests\Support\Processes`. Every service API method has a test through a real socket.
