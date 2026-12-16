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
