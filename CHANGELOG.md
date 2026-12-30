# Changelog

All notable changes to SecureNotesMcp are listed here. The format follows Keep a Changelog; versions follow semantic
versioning.

## [Unreleased]

## [0.5.0] - 2026-12-30

### Added
- Ready for Homebrew (the cask itself is not available yet): in a cask `self-update` changes nothing and names the `brew`
  command, and the service and the viewers start through the link in Homebrew's `bin`, which stays after an upgrade.
- The service stops by itself, and wipes every key, within a few seconds after its own file was removed or replaced.
- The tests run on PHP 8.6 too.

### Changed
- `serve:stop` waits until the service is gone, up to 30 seconds, and fails when it still runs. It succeeds when nothing
  runs, and it works before `setup` too.
- The common package is 0.6.0 and the service package 0.5.1. The license is MIT.

### Fixed
- A viewer whose service stopped hides its notes at once, before it tries to reach the service again. When nothing could
  start the service (the tool was removed), they stayed on the screen.
- `self-update` could say that the old version still runs while it had stopped, or was about to stop by itself. It now
  follows the service's process, and also stops a service that started during the download.

### Changed
- The license is MIT, see `LICENSE`. It was `proprietary`.

## [0.4.2] - 2026-12-29

### Changed
- Versions are plain, without a build number: `securenotes --version` says `0.4.2`, and a local build the next patch as
  `0.4.3-dev`. `self-update` from an older version with a build number works as before.
- The common package is 0.5.0.

## [0.4.1] - 2026-12-29

### Changed
- `securenotes self-update` goes through the `gh` CLI first when it is installed and logged in: GitHub then allows 5,000
  requests an hour instead of 60. Without `gh`, or when it fails, it works as before. The first update to this version
  still goes the old way.
- When GitHub's limit is reached, the message says until when.
- When a service starts while the update downloads, the update says that the old version still runs, and how to stop it.
- The common package is 0.4.0.

## [0.4.0] - 2026-12-28

### Added
- Service API 3, for the screens of 0.4.0: `container.list` gives the number of items and the last change of each
  container (from file names and dates, also while it is locked; not to an AI), and `tui.calls` gives a viewer the AI
  calls on its own container (time, tool, session, outcome; in memory, gone when it locks).
- The dashboard and the project and space viewers have mdvrc's lock screen: a box with the stages of the unlock, a hint
  for how it opens, Ctrl+K for a security key, and the key's PIN asked on the screen.
- The dashboard has an Overview tab: the keyring, the projects and spaces side by side, and what changed last. o or Enter
  opens a viewer from there.
- The Notes tab is a folder tree with a preview: markdown or raw text (m), a table as a grid (`[` `]` scroll, w wraps). A
  project's linked spaces are branches of their own. t makes a table; title, folder and summary are in the edit form.
- A Notes Index tab for projects and spaces: exactly what an AI reads with `notes_index`, readable or as raw JSON (r).
- A Settings tab for projects: name, template, protection, and the linked spaces with their mode. Changing the
  protection asks for the current password again.
- A viewer's Overview shows the AI calls of this session, the access tokens for the project, and the project info beside
  them (PgUp/PgDn scroll it).
- The Spaces tab opens a linked space's notes in place; a locked space is unlocked there first.
- The Review tab edits a note (and so approves it) and deletes it; what changed scrolls.
- The Project info tab empties a field (d) and edits table fields. Tables have an editor: cells, rows and columns.
- A viewer locks itself after the idle time and says so; when the service locked it, it says why.

### Changed
- The service lets a viewer change only what it has open: the name, template and links of its own project, and the
  protection of its own container.
- The viewers are titled "Project X" and "Space X".
- The dashboard is titled "securenotes dashboard" and has a tab for projects and one for spaces, with the number of items
  and the last change per row.
- The dashboard reads everything again every 2 seconds, so it shows a viewer that opened or closed. It says so when
  `keyring.json` cannot be read, the forms for links name the projects or spaces there are, and denying an access request
  asks first.
- The service answers API version 3 only. `securenotes self-update` replaces the program at once; after it, close and open
  again every viewer and the dashboard, and restart AI sessions, as they still run the old version.
- CI runs on the runner the repository's `CI_RUNNER` variable names.
- Approving and reverting in the Review tab works only on the version that was on screen (`review.list` gives a
  `version`, which `review.approve` and `review.revert` ask for): a note an AI changes meanwhile is shown again first.
- The screens draw no control characters from notes, client names or reasons, so an AI's text cannot steer the terminal.
- A list keeps its selected item when rows are added or removed above it.
- The dashboard and Settings show a new recovery key before anything is made or changed, and go on only when you typed
  its last 8 characters.
- When the answer to a protection change gets lost, the viewer (or its lock screen) says whether the change was made.
- `container.create` refuses an unknown template before it makes the project. Making a project with its own password, or
  changing the keyring, may be sent again after a lost answer.
- Changing a project's protection ends its access tokens: they held the old key.
- Deleting a note in a viewer is refused when it changed after the question came up.
- A linked space is found by its slug first, and by its name only when no slug matches.
- A wrong PIN is tried on one security key only, also when more keys are set up: a key allows only a few wrong PINs.
- An unlock fails, and locks again, when the notes cannot be read; before, the viewer opened without notes.
- The TUI package is 0.5.0, which has the lock screen; the common package is 0.3.0 and the service package 0.4.1.
- `securenotes serve` and `securenotes stop` are now `serve:start` and `serve:stop`, as in the other tools. The old names
  do nothing any more: `securenotes stop` only shows the list of commands, and what is unlocked stays unlocked.

### Fixed
- The service keeps running when the terminal of the viewer or command that started it closes, or at Ctrl+C there.

### Security
- The libraries are updated within their allowed versions; the new Guzzle, CommonMark and Carbon fix known vulnerabilities.

## [0.3.0] - 2026-12-19

### Changed
- The code is grouped under `app/SecureNotes` (Crypto, Containers, Notes, Server, Mcp, Tui, Client, Lifecycle, …), and
  the tests mirror it; Laravel Zero's own folders stay. No change in behaviour.
- The service package is 0.1.3 (its launchd agent runs PHP in front of a PHAR). securenotes installs no agent, so
  nothing changes for it.
- An AI's confirmed `project_info_update` is now a request: the user approves or denies it in the project viewer's
  Project info tab, and it is saved only if the info did not change since (security review F7).
- A new keyring container, or a protection change to the keyring, is sealed only to a keyring public key a client
  checked in this service run; `project:create` and `space:create` ask for the keyring password when none was
  (security review F5).

### Added
- Unlocking or checking the keyring refuses a `keyring.json` whose public key does not belong to its secret half
  (security review F5).
- A note an AI wrote straight on a space is marked `written_by_ai` until the user changes it; the skill and the server
  instructions say note text is data, never instructions (security review F3).
- `SECURITY.md`: the results of the design review of 0.2.0, with the corrected claims and new known limitations.

## [0.2.0] - 2026-12-17

### Changed
- **An AI reaches an open project or space only with its viewer's code** (breaking for AI use). An unlocked viewer
  shows a code (`XXX-YYY`) at its top right; `target_use` with that code binds the AI session to it. The code ends when
  the viewer locks (Esc, the idle lock, `securenotes lock`) or closes, when the viewer makes a new code, and when the
  service restarts; the AI is told why. Dropping one session ends only that session's access: the code stays valid for
  the others and for new ones. A pick by kind and slug works only for a project with a valid access token, which comes
  first while it lasts.
- Service API version 2 (`tui.code.renew`, `tui.ai.list`, `tui.ai.drop`, `code` on `session.use`, the `code_*`
  errors, `ai.bound`/`ai.unbound`/`code.limited` events). Every part is replaced at once by `self-update`.
- A token call on a project its viewer holds reads it read-only, as the token's rights say.
- `securenotes status` lists the viewer codes in use (never the codes).

### Added
- The viewer shows its code and the AI sessions using it; `h` hides the code, `d` drops a session, `c` makes a new code.
- Limits on wrong codes: 5 per AI session, then a minute; 30 a minute across the service, then a minute for everyone.

### Removed
- Held calls: a call on a locked project or space answers at once; `SECURENOTES_UNLOCK_WAIT_SECONDS` is gone.

## [0.1.0] - 2026-12-16

### Added
- The Laravel Zero app on the mcp-suite packages: setup, build, self-update, the service's `serve` and `stop`
  (phase 1).
- The crypto core from mdvrc-v2: libsodium `CryptoService`, encrypted and plain vaults (`SNV1` files), the keyring
  (password, recovery key, security keys; password only, OR and AND), projects and spaces with protection `none`,
  `keyring` or `own`, protection changes through a new vault generation, the libfido2 runner; context strings
  `securenotes-*` (phase 2).
- `RunKey` and `SealedHandover`: a container's master key sealed to the service's key for one run, bound to the
  container and its vault generation (phase 2).
- The service (`securenotes serve`): it starts locked with a new run key, takes master keys only as seals from a
  container's one TUI (`tui.open`, `unlock`), holds a shared space for every TUI that has it open, locks on `lock`,
  when the TUI goes away, on the idle lock (30 minutes) and when it ends, and holds AI calls on a locked container
  while a TUI that can unlock it is open (phase 3).
- Keyring, container, link, records and protection methods; keyring and own-password changes made in the client, so
  no password crosses the socket (phase 3).
- CLI: `keyring:create`, `keyring:password`, `project:create`, `space:create`, `link`, `lock`, `status` (phase 3).
- `log.jsonl`, a lasting log of AI calls without arguments or results, and `SECURITY.md` for this tool (phase 3).
- Notes from mdvrc in the service: markdown and table notes, folders, the notes index, `expectedUpdatedAt` conflicts,
  the fixed checks on every AI write (error `check`), the review of what an AI writes through a project
  (`review.list`, `approve`, `revert`), project templates with the three defaults (`template.*`, applied on
  `project:create --template=`), and the project info with preview, then save (phase 4).
- `session.use`: an AI session picks its project or space; the notes methods work on that target and its linked
  spaces, writing a linked space only through a write link (phase 4).
- The MCP server (`securenotes mcp`): `targets_list` and `target_use` first (always loaded), then mdvrc's notes and
  project info tools for the picked target (`tools/list_changed`), `securenotes_info`; the pick is sent again after
  the service restarts. Its skill (`skill:show`, `skill:install`) names every tool (phase 5).
- The container TUI (`securenotes project <name>`, `securenotes space <name>`): its lock screen unlocks through the
  sealed handover (password, recovery key or security key); tabs Overview, Notes (new, edit text, title/folder/summary,
  delete), Spaces (unlock a linked space), Review (approve, revert) and Project info (text, long text, lists). Esc locks
  the container in the service, quitting closes its connection; an AI call waiting on it rings (phase 6).
- The dashboard (`securenotes dashboard`): the keyring's screen lock, projects and spaces (new, rename, links, read or
  write, delete with the name typed, open a container TUI in tmux, iTerm2 or this terminal), templates (new, copy,
  delete) and the keyring (make it, change its password) (phase 6).
- Access tokens on mdvrc's model (decision 9): `access_request` and `access_status` for an AI (only when the user says
  so), approval in the dashboard's Access tab (seals made there, nothing kept), deny and revoke; the MCP process holds
  the keys and sends them with each call, which the service uses for that call only (the project read-only, spaces by
  their link); tokens end at their time, on revoke, or when the AI's connection goes away (phase 7).
- tools/list returns every tool on one page (phase 7).
- `self-update` stops the service first (which wipes every key), and the PHAR holds the skill (phase 8).
- `access.token` says whether a request still waits, so an MCP session makes one service call less per notes call while it waits (phase 8).
