# SecureNotesMcp

`securenotes` keeps encrypted notes in **projects** and **spaces**. A space holds shared knowledge and can be linked
to several projects, read-only or writable. Everything is encrypted at rest with libsodium, opened with a keyring
password, a recovery key or a security key. An AI uses it through the MCP server (`securenotes mcp`); you through the
dashboard, a viewer per project or space, and the CLI. One service per user owns the data; the first command or MCP
call starts it, and it holds a container's key only while you have that container open.

Part of the mcp-suite. Design: `docs/secure-notes/plan/secure_notes.md` in the workspace repository.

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

An unlocked viewer shows a code at its top right, such as `AI K7M-Q3P · 0`. Give that code to an AI to let it reach
that project (and its linked spaces) or space; the code ends when the viewer locks or closes, and the AI then asks for
the new one. In the viewer's Overview tab you see which AI sessions use it, drop one (`d`) or make a new code (`c`);
`h` hides the code on a shared screen. Dropping a session cuts off only that one; the code keeps working for the
others. For access to a project without its viewer, approve an AI's access request in the dashboard.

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
