# SecureNotesMcp

`securenotes` keeps encrypted notes in **projects** and **spaces**. A space holds shared knowledge and can be linked
to several projects, read-only or writable. Everything is encrypted at rest with libsodium, opened with a keyring
password or a recovery key (security keys can open it too, but nothing adds one yet). An AI uses it through the MCP
server (`securenotes mcp`); you through the
dashboard, a viewer per project or space, and the CLI. One service per user owns the data; the first command or MCP
call starts it, and it holds a container's key only while you have that container open.

Part of the mcp-suite. Design: `docs/secure-notes/plan/secure_notes.md` in the workspace repository.

## Install
Download the `securenotes` PHAR from the latest release, put it on your `PATH` (for example
`/usr/local/bin/securenotes`) and run:

```bash
securenotes setup
```

Updates: `securenotes self-update` (it stops the service, which locks everything). It uses the `gh` CLI when that is
installed and logged in, and works without it too. Then close and open again every viewer and the dashboard, and restart
your AI sessions: they still run the old version.

A build of your own (`php securenotes build`) goes in place with `mv`, never with `cp` over the installed file: a running
service notices that its file was replaced and stops by itself, and after `cp` it may not be able to do that cleanly.

```bash
mv builds/securenotes ~/.bin/securenotes
```

### Homebrew
A Homebrew cask is planned but **not available yet**; until then, install as above. Moving to it from a PHAR you put in
place yourself (here in `~/.bin`) will go like this:

1. Stop the service with `securenotes serve:stop`. This locks everything.
2. Remove the old file with `rm ~/.bin/securenotes`, so your shell does not find it before Homebrew's.
3. Install the cask. Your notes and settings stay in `~/.securenotes`, so `setup` is not needed again.
4. Open your viewers and the dashboard again, and restart your AI sessions. An MCP registration with the full path of the
   old file has to change to `securenotes`.

Homebrew then does the updates (`brew upgrade --cask`): `securenotes self-update` changes nothing in a cask and names the
command. An upgrade stops the service, which locks everything.

### Releases
A release is made by pushing a version tag (such as `0.1.0`) on master: the release workflow tests, builds the PHAR and
publishes it with that version's section of `CHANGELOG.md`.

## Use it yourself

```bash
securenotes keyring:create        # one password for every project and space on the keyring
securenotes dashboard             # projects, spaces, links, templates, the keyring
securenotes project acme          # unlock a project and work in its notes; quitting locks it
```

An unlocked viewer shows a code at its top right, such as `AI K7M-Q3P · 0`. Give that code to an AI to let it reach
that project (and its linked spaces) or space; the code ends when the viewer locks or closes, and the AI then asks for
the new one. In the viewer's Overview tab you see which AI sessions use it, drop one (`d`) or make a new code (`c`);
`h` hides the code on a shared screen. Dropping a session cuts off only that one; the code keeps working for the
others. For access to a project without its viewer, approve an AI's access request in the dashboard.

### The screens
Every screen opens on a lock screen when there is something to unlock: type the password or a recovery key, or press Enter
on an empty field (or Ctrl+K) for a security key (nothing adds one yet). When the key wants its PIN, the lock screen asks
for it. Tab and Shift+Tab switch tabs; Esc or Ctrl+L locks, Esc twice quits, and a screen left alone locks itself
(`SECURENOTES_IDLE_LOCK_SECONDS`, 30 minutes by default). A space that a project's viewer also has open
stays open on your screen; only its code ends.

A new recovery key is shown before anything is made or changed: write it down and type its last 8 characters to go on.

`securenotes dashboard`:

| Tab | What | Keys |
|---|---|---|
| Overview | the keyring, projects and spaces, what changed last | Left/Right pick a list, `o` or Enter opens a viewer |
| Projects, Spaces | one list each (`●` is open in a viewer) with its details | `n` new, `r` rename, `l` link, `u` unlink, `w` read/write, `d` delete, `o` or Enter opens a viewer |
| Access, Templates, Security | AI access requests, project templates, the keyring and its password | in the status line |

`securenotes project <name>` and `securenotes space <name>`:

| Tab | What | Keys |
|---|---|---|
| Overview | a summary, which AI sessions reach it, what AIs did in this session, and a project's info | `h`, `c`, `d` (above), PgUp/PgDn scroll the info |
| Notes | a folder tree with a preview; `▦` is a table, `◆` waits for review | `n` note, `t` table, `e` or Enter edits, `d` deletes, `m` raw text, `f` hides the tree, `[` `]` and `w` for tables |
| Spaces (project) | the linked spaces; their notes open inside the tab | Enter opens (and unlocks) one, Esc goes back |
| Review (project) | what AIs wrote and you did not approve yet | `a` approve, `r` revert, `e` edit, `d` delete |
| Notes Index | exactly what an AI reads with `notes_index` | `r` raw JSON |
| Project info (project) | the fields of its template, and AIs' requests to change them | `e` or Enter fills in, `d` empties, `v` reads a request |
| Settings (project) | name, template, protection and linked spaces | Enter changes, `d` unlinks a space |

## Use it from Claude Code

Register the MCP server (each Claude session runs its own `securenotes mcp`; the first call starts the service):

```bash
claude mcp add securenotes -- securenotes mcp
securenotes skill:install
```

Or add it behind the mcp-gateway as a stdio upstream:

```bash
mcp-gateway server:add securenotes --stdio=securenotes --arg=mcp
```

Through the gateway its tool cache shows the three pick tools (`targets_list`, `target_use`, `securenotes_info`); the
notes tools are listed once a session picks a project or space.

An AI reaches a project or space only with the code its unlocked viewer shows. With an access token you approved in the
dashboard it reaches one project without its viewer (read-only), and that project's linked spaces by their link's
mode.

## License

MIT, see [LICENSE](LICENSE).
