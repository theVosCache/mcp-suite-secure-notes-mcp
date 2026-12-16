# Changelog

All notable changes to SecureNotesMcp are listed here. The format follows Keep a Changelog; versions follow semantic
versioning.

## [Unreleased]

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
