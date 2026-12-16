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

Updates: `securenotes self-update`.
