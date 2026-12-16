# SecureNotesMcp

`securenotes` keeps encrypted notes in **projects** and **spaces**. A space holds shared knowledge and can be linked
to several projects, read-only or writable. Everything is encrypted at rest with libsodium, opened with a keyring
password, a recovery key or a security key. An AI uses it through the MCP server (`securenotes mcp`); you through the
dashboard, a TUI per project or space, and the CLI. One service per user owns the data; the first command or MCP call
starts it, and it holds a container's key only while you have that container open.

Part of the mcp-suite. Design: `docs/plan/secure_notes.md` in the workspace repository.

## Install
Download the `securenotes` PHAR from the latest release, put it on your `PATH` (for example
`/usr/local/bin/securenotes`) and run:

```bash
securenotes setup
```

Updates: `securenotes self-update` (it stops the service, which locks everything; unlock again in the TUIs).

A release is made by pushing a version tag (such as `0.1.0`) on master: the release workflow tests, builds the PHAR,
publishes it with that version's section of `CHANGELOG.md`, and commits the raised build number back.

## Use it yourself

```bash
securenotes keyring:create        # one password for every project and space on the keyring
securenotes dashboard             # projects, spaces, links, templates, the keyring
securenotes project acme          # unlock a project and work in its notes; quitting locks it
```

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

An AI reaches a locked project or space only while you have it open and unlocked in its TUI.
