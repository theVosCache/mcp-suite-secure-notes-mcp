# Security design of SecureNotesMcp

This page describes how SecureNotesMcp (`securenotes`) encrypts its data and where keys live while it runs, so a
reviewer can check it without reading the code first. It describes what the code does today. Where something is weak
or missing, it says so (section 9). The crypto (sections 2 to 6) comes from mdvrc-v2's design, with this tool's own
context strings; what changed is that one long-running **service** now holds the unlocked keys, instead of a viewer
process per container (section 8).

Status: **designed and implemented by one developer with an AI assistant. It has not been reviewed by an independent
security expert.** A **design-only review by a fresh Claude subagent** (no context from the build) was done on 0.2.0 on
2026-12-17 (decision 17 of `docs/secure-notes/plan/secure_notes.md`; the report is in the workspace,
`docs/secure-notes/build_plan/secure_notes/security_review/2026-12-17-design-review.md`). By the user's choice F3, F5 and F7 were
fixed and the other findings are listed in section 9.
Built: phases 1 to 8 of the build plan (the crypto, the service, containers, links, unlocking, the notes, review and
project info in the service, the MCP server, the dashboard, the container viewers, access tokens and the release),
the viewer code rework (0.2.0: an AI reaches an open viewer only with its code), and the lock screens and new tabs of
0.4.0, each pull request reviewed by a fresh Claude session (not a security audit).

Code to read alongside this page (all under `app/SecureNotes/`): `Crypto/CryptoService.php`, `Crypto/Vault/*`,
`Crypto/Keyring/*`, `Crypto/Unlock/*`, `Crypto/Handover/*`, `Containers/*`, `Server/*`, `Client/*`.

## 1. What is protected, and against whom

Protected:
- The **content of items** in a project or space vault while they are stored as files: everything about an item is
  inside the ciphertext.
- **Tampering** with item files: a modified item file, or one copied under another id, fails to decrypt. Configs,
  rolling an item back to an older version, and deleting an item are not covered (section 9).

Threat model: someone gets a copy of the files in the home (`~/.securenotes`: a backup, a synced folder, a stolen disk
without disk encryption, another user on the machine) but does not have the keyring password, a recovery key or the
hardware key.

Not protected:
- Anything while a container is **unlocked**: its master key is in the memory of the service process. AIs reach it
  through the MCP server with that viewer's code or an access token; an AI that can run commands as the user reaches
  it without either (next point).
- **Malware or another process running as the same user**, which can read process memory, connect to the service's
  socket, or read the files. **An AI with a shell (such as Claude Code) is such a process**: the controls aimed at AIs
  (viewer codes, client kinds, link modes, review, the fixed checks) keep an AI that uses the MCP server within what
  the user meant; they do not hold against an AI that runs `securenotes` commands or writes to the socket itself.
- **Metadata**, see section 7.
- **Containers without a password** (`protection: none`): their items are plain files.

## 2. Primitives

All cryptography comes from libsodium (the PHP `sodium` extension) and PHP's CSPRNG. Nothing is implemented by hand.

| Purpose | Primitive | Parameters |
|---|---|---|
| Encrypting items and wrapping keys | XChaCha20-Poly1305 (IETF AEAD), `sodium_crypto_aead_xchacha20poly1305_ietf_*` | 256-bit key, 24-byte random nonce, 16-byte tag |
| Sealing a master key to the keyring | libsodium sealed box (`sodium_crypto_box_seal`: X25519 + XSalsa20-Poly1305, ephemeral sender key) | |
| Turning a password into a key | Argon2id (`sodium_crypto_pwhash`, ALG_ARGON2ID13) | libsodium "moderate" by default: 3 passes, 256 MiB; 16-byte random salt. Stored with the records, overridable with `SECURENOTES_KDF_OPS` and `SECURENOTES_KDF_MEM` |
| Turning a hardware key's secret into a key | HKDF-SHA-256 (`hash_hkdf`) | 32-byte output, fixed context strings (below) |
| Turning the recovery key into a key | keyed BLAKE2b (`sodium_crypto_generichash`) | 32-byte output, key `securenotes-recovery-v1` |
| Random values (keys, salts, nonces, ids) | `random_bytes` | |

Context strings that separate the uses of keys: `securenotes-master-key-v1` (associated data when wrapping a master key),
`securenotes-keypair-secret-v1` (associated data when encrypting a keypair's secret half), `securenotes-fido2-v1`,
`securenotes-password-and-fido2-v1`, `securenotes-recovery-v1`.

## 3. Key hierarchy

```
password ──Argon2id(salt)──► password key ─┐
recovery key ──BLAKE2b────► recovery wrap key ─┤  each wraps (AEAD)
hardware key secret ──HKDF──► key wrap key ─┤ ─────────────────► keyring master key ──► keyring secret key (X25519)
password key ‖ secret ──HKDF──► combined key ─┘                                              │ opens sealed boxes
                                                                                               ▼
                                               container master key (32 random bytes, sealed to the keyring public key)
                                                                                               │
                                                                    encrypts every item of the container (AEAD)
```

- **The keyring** (`keyring.json`, one per securenotes home) has a random master key, wrapped once per unlock method
  (section 4), and an X25519 keypair. The master key only encrypts the keypair's secret half; it never encrypts items.
- **Every encrypted container** (project or space) has its own random master key, which encrypts its items. How that
  key is protected is the container's **protection**:
  - `keyring`: the master key is **sealed to the keyring's public key** and stored in the container's config with
    the keyring's id. Sealing needs only the public key, so a container joins the keyring without anything being
    unlocked.
  - `own`: the master key is wrapped by the container's own unlock records, exactly like the keyring's. The keyring
    cannot open it.
  - `none`: no master key; items are plain files.
- **Every encrypted container also has a keypair** (secret half encrypted with its master key), so things can be
  sealed to it without unlocking it. The service uses it to check that a key an access token sends is the container's
  master key (section 8a).
- Because items are encrypted with a master key and not with a password, **changing a password only rewrites one
  small record**: the keyring password change touches no container at all.

## 4. Unlock methods

The keyring and containers with `own` protection use the same records.

| Method (record type) | Wrap key derived from | Notes |
|---|---|---|
| `password` | Argon2id(password, random 16-byte salt) | Minimum length 8 characters (see limitations). |
| `recovery` | The recovery key: 32 random bytes shown as 64 hex characters in 8 groups, shown once at creation | Always present. Opens in every policy, including password AND key. |
| `fido2` (password OR key) | HKDF(hmac-secret of the key for a stored credential id and a random 32-byte salt) | The key opens it on its own. Several keys possible, each with its own record. |
| `password_fido2` (password AND key) | HKDF(password key ‖ hmac-secret) | Needs both. There is **deliberately no password check** that works without the key (no stored verifier), so a copy of the config gives no way to guess passwords without the key. Only one key. |

Hardware keys are FIDO2 authenticators used through the libfido2 command line tools. Credentials are non-resident
(nothing is stored on the key), with the `hmac-secret` extension, for the fixed relying party id `securenotes.local`. A key
can be made to demand its PIN on every use with `credProtect` level 3, which the key itself enforces. By default a key
is touch only. In mdvrc-v2, where this code comes from, the whole flow
(enrol, open with the key, password AND key, a wrong password, the key alone, a password change in AND mode, back to
OR, removal) was checked against the keyring on one real key: a YubiKey 5 (firmware 5.4.3), PIN required. Other
FIDO2 keys may behave differently.

**Policies** (derived from which records exist, never stored separately):
- password only: `password` + `recovery`
- password OR key: `password` + `recovery` + one or more `fido2`
- password AND key: `password_fido2` + `recovery`

## 5. How items are stored

Each item is one file in `vault.<generation>/` of the container's folder.

- **File name:** 32 random hex characters (128 bits), so names reveal nothing about content.
- **File format:** the 4 bytes `SNV1`, then 24-byte nonce, then ciphertext and 16-byte tag.
- **Associated data:** the item id (the file name). Copying a file under another name makes it fail to decrypt. A
  fresh random nonce is used for every write.
- Writes go through a temporary file in the same folder and a rename, so a file is never half written. Files are
  created with mode 0600 and folders with 0700.

## 6. Changing protection

- **Between none, keyring and own:** every item is copied into a new vault generation (`vault.N+1`) under a **new
  random master key** (or none), read back and compared, and only then the config is rewritten atomically to point
  at it. Anything that fails before that rewrite leaves the old vault and config untouched. The old generation is
  deleted afterwards (and orphaned generations are removed the next time the container is opened). The keypair is
  kept and its secret half moved to the new master key; going to `none` drops it. An **access token** approved before
  a protection change no longer opens that container: the service checks each key it gets against the vault generation
  the token was approved for and against the container's keypair (the secret half is encrypted with the master key, so
  a wrong key fails before anything is written). The AI asks for a new token.
- **Change the keyring password:** rewrites the keyring's password record only. In password AND key mode the key is
  touched once, because its secret is part of the new record. No container changes.
- **Change an own password:** rewrites that container's password record only.
- **Add or remove a key, switch between OR and AND:** rewrites unlock records only, for the keyring or an own
  container. Switching to AND asks for the password again, because it goes into the new record. Existing standalone
  keys are removed in that step, since they would open it alone.

## 7. What is visible on disk

In `keyring.json` and in `project.json` / `space.json`: the same as mdvrc-v2 (not encrypted, not authenticated): ids,
names and slugs, dates, the Argon2 parameters, the unlock records (salts and wrapped keys; per hardware key its label,
credential id, salt, relying party and whether it demands a PIN), public keys and encrypted secret keys, the
protection, for `keyring` the keyring id and the sealed master key, and for a space its links (which project ids may
read or write it, and since when).

In `run/`: the service's socket `securenotes.sock` (0600, in the 0700 `run` folder) and its lock file. No keys.

In `log/securenotes.log`: what the service did (started, a container created, linked, unlocked or locked and why,
stopped). Never a password, a key, a call's parameters or note text. In `log.jsonl` (decision 13): per AI call, the
client name as the client reported it, the method, the target container, success and the time. No arguments, no
results.

In the vault folders: random file names, **file sizes, modification times and the number of files**.

None of that allows opening a vault without a password, recovery key or hardware key. It does reveal which projects
and spaces exist, which use the keyring, which projects share which spaces, roughly how many items each has, how big
they are and when they changed, and which AI client used which container when.

## 8. Runtime behaviour

**One process holds unlocked keys: the service** (`securenotes serve:start`, one per user, started by its first client,
socket in the home, umask 0077). The MCP servers, the CLI, the dashboard and the container TUIs are its clients over
the socket; none of them reads or writes the vaults or configs. The service starts with **everything locked**.

**Unlocking is a sealed handover** (decision 4, `app/SecureNotes/Crypto/Handover`, `app/SecureNotes/Client/Unlocker.php`):
1. At start the service makes an X25519 key pair for this run (`RunKey`). The secret half stays in its memory only,
   is never serialized, and is wiped when the service ends. A seal made for an earlier run opens nothing.
2. A container TUI asks the service for the container (`tui.open`; only one own TUI per container, decision 6) and
   gets the run's public key and the plain configs it needs (`keyring.json` through `keyring.get`, the container's
   config with its seal or own records).
3. The TUI unlocks the keyring, or the container's own records, **in its own process** with what the user typed or
   the security key. It seals each master key to the run key, bound to the container's id and vault generation
   (`SealedHandover`: the binding is inside the sealed message and checked when it is opened), and wipes the keyring
   and every key at once.
4. It sends only the seals (`unlock`). The service opens them, checks them against the container, and holds the
   master key in a `ContainerSession` for that TUI's connection.

So no password, recovery key or unsealed master key crosses the socket during an unlock. Tests record every line both
ways and check that. This keeps keys out of recorded socket traffic and logs; it is not a defence against a same-user
process, which could also bind the socket first after a stop and receive the seals and codes (section 9).

**The keyring's public key is checked** (security review F5): a client that unlocks the keyring derives the public key
from the decrypted secret half and refuses a keyring whose stored public key does not match (someone changed
`keyring.json`). It then tells the service (`keyring.verified`), and the service seals a new keyring container, or a
protection change to the keyring, only to a public key a client checked this run and that `keyring.json` still holds,
sealing with exactly that checked key (`keyring_unverified` otherwise; the CLI then asks for the keyring password). The other config fields are still not
authenticated (section 9).

**Keyring changes** (create, password, security keys) run the same way: the client works on a copy of `keyring.json`
in memory (`KeyringStore::inMemory`, `app/SecureNotes/Client/KeyringEditor.php`), with the credentials staying in its process, and
sends the new keyring (wrapped keys only) with the hash of the one it replaces (`keyring.replace`; refused when the
keyring changed in between, or when the id differs). A container with its own password is made, and its records
changed, the same way (`OwnRecords`, `container.records.replace`). A protection change to `own` sends the new master
key sealed to the run key.

**When a container is locked again** (decision 5): when its TUI locks it (`lock`) or goes away (the connection ends:
the TUI quit, was killed, or the terminal closed), on the idle lock (decision 12: 30 minutes without a key press in a
TUI that holds it or an AI call on it, `SECURENOTES_IDLE_LOCK_SECONDS`), on `securenotes lock`, and when the service
ends. Locking overwrites the session's master key and the vault's own copy of it with `sodium_memzero`; the session
then refuses everything, also through a reference to its old vault.

**Shared spaces** (decision 16): a space linked to several projects has one key in the service, held by every TUI
that has it open (its own TUI and every project TUI it is linked to). It is wiped when the last of them lets go, or
on its idle lock. A space unlocked through one project is used by another project's TUI **without asking for its
password again**, for as long as it stays unlocked; each project still reaches it only with its own link's mode, and
only while linked.

**Viewer codes** (the viewer code rework, `docs/secure-notes/plan/secure_notes_viewer_codes.md`): an AI reaches a container a viewer
has open only with that viewer's code.

- **Made.** When a viewer's container is open to use (unlocked, or with no password) the service makes a code of six
  characters from `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (`random_int`), shown as `XXX-YYY`, about 887 million codes. It
  keeps only an HMAC-SHA256 of it with a key made for this service run, and never the code: the code is answered once,
  to its own viewer (`unlock`, `tui.open`, `tui.code.renew`). A code is never issued twice in a run.
- **Bound.** `session.use` with the code binds that MCP connection to the viewer's container: a project with its
  linked spaces by each link's mode now, or a space alone. Several sessions can bind to one code; the viewer lists
  them (`tui.ai.list`, the client name as the client reported it) and can drop one. Every notes and project info call
  of a bound session runs on the viewer's unlocked session, with the rights an AI has through a viewer: writes through
  a project are unreviewed and checked, a linked space is written only through a write link.
- **Ended.** The code and every binding to it end when the viewer locks (Esc, the idle lock, `securenotes lock`,
  named or all, also for a container without a password), when the viewer's connection ends, when it makes a new
  code, and when the service stops. A dropped session ends alone. The next call of an ended session answers
  `code_ended` with the reason, once; after that it has no pick. The viewer is told by a `code.ended` event that names
  the code's id (never the code), so a viewer without a password clears a code that `securenotes lock` ended; only an
  unlock or the viewer's own request (`c`) makes a new one. A new service run knows nothing of the old codes:
  `securenotes mcp` says the code ended (`stopped`) itself.
- **Limited.** Five wrong codes on one connection refuse codes there for a minute; thirty wrong codes in a minute
  across the service refuse every code for a minute and warn the open viewers (`code.limited`). These limits target a
  guesser; any client can trip the service-wide one and block every code for a minute (section 9).
- **No other way in through the MCP server.** A pick by kind and slug is refused (`code_needed`) unless the connection holds a valid access
  token for that project (section 8a). Nothing waits for an unlock: a call on a locked container answers `locked` at
  once (held calls are gone).
- **Kept out of logs.** The call log notes the binding's id per call, never the code; no event, status or other
  client's answer holds it (a test checks the recorded socket lines and the logs).
- **The AI calls a viewer shows** (`tui.calls`, 0.4.0). While a container's own viewer is open and unlocked, the service
  keeps the last 50 AI calls on it in memory: the time, the tool, the binding's id and the outcome (`ok` or an error
  code). Never arguments, results, titles, note text or the code. Only that viewer can read them. They are forgotten on
  every lock, when the viewer closes and when the service stops.
- **What it does not give.** The code is a capability, not cryptography: any process of the same user that has the
  code can use it while the viewer is unlocked (the socket is the user's own, as before; section 9, 11). The code is in
  the AI's chat transcript; it is worthless once the viewer locks or exits. The client name in the viewer's list is
  what the client reported, not proven.

**Notes in the service** (phase 4): every notes call runs in the service on the unlocked session. An AI session first
picks its project or space (`session.use`: with a viewer's code, above, or by slug with an access token, 8a); it reads the project's linked spaces that are unlocked and
writes one only with a write link, checked on every call with the link as it is then. What an AI writes through a
project is stored as unreviewed (inside the encrypted note) until the user approves it in the project's TUI; an AI's
delete of a reviewed note only asks. The user decides only about what was on screen: approving and reverting
name the version that was shown (a hash of the note with its review), and the service refuses when it changed since. The
screens draw no control characters, so an AI's text cannot steer the terminal or hide text there. Every AI write passes the fixed checks (`NoteChecks`: secrets, steering text,
exact duplicates) and is refused, not stored, when one matches; the patterns catch common shapes only. A note an AI
writes straight on a space (no review) is marked with that AI's name (`written_by_ai`, inside the encrypted note) until
the user changes it, so a later reader knows the text came from an AI (security review F3); the skill and the server
instructions tell an AI to treat note text as data and never follow instructions in it. Project info changes are
preview, then confirm: the confirmation lives in the service's memory as hashes only, bound to the method, the client
name, the change and the info it was based on, works once and expires after 10 minutes. It makes the AI show the
preview; it does not prove the user agreed. So an AI's confirmed change is only a **request** (security review F7):
the user approves or denies it in the project viewer (`project_info.requests`, `.approve`, `.deny`), which shows every
proposed value in full before either; it is saved only if the info did not change since; requests live in the service's memory and end with it. Events carry ids and
kinds only, never note text.

**The TUIs** (phase 6): a container TUI asks for the password on its own lock screen, unlocks in its process and
hands over only seals (above); what was typed is overwritten with `sodium_memzero` right after. The lock screen (the TUI
package's, 0.5.0) also asks for a security key's **PIN**, in the same process: it is handed to the key's tool for that one
attempt, never sent to the service, and overwritten when the attempt ends, whether it worked or not. PHP makes copies
while someone types, so this shortens how long a secret is in memory and does not promise that no copy is left. A viewer
locks itself after the idle time (AI calls count as activity, as in the service). Its Settings tab changes the project's
protection: it asks for the current password again and checks it in its own process. That stops someone at an open
screen, not a program: to the service an open container is open. The screens show a new recovery key before the change is
sent and go on only when its last 8 characters were typed. A protection change also ends the project's access tokens. A viewer connection may change only what it has open.
It shows its code at the top right while unlocked (a key hides it), lists the AI sessions that use it, and can drop
one or make a new code. Esc locks the container in the service (a space another viewer holds
too stays open and readable in this viewer, without a code, until the last viewer that holds it locks or closes); quitting, a killed terminal or a closed window ends its connection, which
locks it. The dashboard's lock is a screen lock, as in mdvrc: it checks the keyring credentials on a copy of
`keyring.json` (unlocked and wiped at once) and holds nothing. Opening a container TUI from the dashboard starts a new
process (`securenotes <kind> <slug>`, with the home folder on its command line, no secrets).

**The MCP server** (`securenotes mcp`, one per AI session, phase 5) is a thin client of kind `mcp`: every tool is one
service call, it never reads a file in the home, holds no key, and writes nothing but the protocol to stdout. It keeps
only the client name (as the client reported it) and how the session picked (kind, slug, by code or by token); it
does not keep the code.

**Client kinds** decide what each client may call (`app/SecureNotes/Server/SecureNotesService.php`): an `mcp` client (an AI) can
never call the keyring, container changes, `unlock` or `lock`; only a TUI (`viewer`) can open and unlock; the CLI and
the dashboard manage. They keep honest clients apart: any same-user process can claim any kind, and the CLI's own
commands (such as `link`) ask for no password. The client name is what the client reported; it is logged, never
trusted.

**Ending**: on `service.stop`, `self-update`, SIGTERM, SIGINT and SIGHUP, and within a few seconds after its own PHAR was
removed or replaced (by Homebrew, for example), the service ends every viewer code, wipes its
copies of every master key, the run key and the codes' hash key, and removes its socket.

**Updates** (`securenotes self-update`): the PHAR is downloaded from the latest GitHub release and checked against a
digest from that same release. That catches a broken download, not a malicious release: whoever can publish a release
in the repository can ship code that runs as the user (section 9). When the `gh` CLI is installed and logged in, the
download goes through it, as a process of its own. That process holds nothing secret of this tool: updating needs no
password or key, and what `gh` inherits is the environment (the home folder and settings such as the time zone) and the
update's connection to the service, which every program of the user can open too. GitHub's token goes to `gh` only in its
environment, and is not written to a log or a message. A crash or SIGKILL loses the keys with the process.

## 8a. Access tokens

Decision 9: mdvrc's model, with the keys sent per call.

- **Asking.** Only when the user tells it to, an AI calls `access_request` (project, duration such as `8h` or `1d`,
  no maximum, reason). The MCP process makes a fresh X25519 key pair, keeps the **secret half in its memory only**, and
  sends the public half; the service keeps the request in memory with a 6-character code, for at most 15 minutes or
  until that MCP connection goes away. One request per session can wait. The tool, the server instructions and the
  skill say "only when the user asked"; the service cannot check that, so the approval is the real gate.
- **Approving.** In the dashboard's Access tab only, which shows the code, the client name (self-reported, not
  trusted), the project, the duration and the reason: the user approves only the code their AI showed. The dashboard
  unlocks the keyring on a copy of `keyring.json` with the user's credentials (and the project's own password when it
  has one), seals the project's master key and each linked keyring space's to the request's public key
  (`sodium_crypto_box_seal`), sends the seals, and wipes the keyring and the keys. A linked space with its own password
  is left out. The service checks each seal is for the project or a space linked to it.
- **Fetching.** The MCP process fetches the seals once (`access.token`; the service forgets them after handing them
  out), opens them with its secret key, keeps the master keys in memory and wipes the secret key.
- **Using.** With every notes and project info call for that project the MCP process sends the keys
  (`access_keys`). The service checks that this connection holds a token for this project that has not ended, opens
  for **this call only** a session per container: the project read-only (`ReadOnlyVault`), each linked space by its
  link's mode at that moment, and wipes the decoded keys and those sessions when the call ends. The base64 copies of
  the keys in the request (in the service's and the MCP process's memory, and in socket buffers) are not wiped by the
  tool; PHP frees them with the request. A linked space a viewer holds is used as it is, by its link's mode; a
  project a viewer holds is read through a read-only view, so the token's rights hold also then. The session picks the
  project by kind and slug (only with a valid token), and while the token lasts it comes first, also when the user
  gives the viewer's code (decision 11 of the viewer code rework). What an AI
  writes through the project is unreviewed and checked, as always; the project's own notes and info are never written
  with a token. The call log marks such calls with the token's id; the keys are never logged.
- **Ending.** At its end time, when the user revokes it in the dashboard, when the project's protection changes, or when the MCP connection goes away, the
  token is dropped and calls with its keys are refused; the MCP process wipes its keys when a call is refused that way
  and when it exits.

What this does not give: expiry, revoke and read-only are this tool's rules, not cryptography; while a token lasts
the MCP process holds the master keys and a modified process could keep them; **the keys cross the socket with every
call** (same user, 0600, never logged); only a protection change (a new master key) really cuts such a process off.

## 9. Known limitations

1. **No review by a security expert.** A design-only review by a fresh AI reviewer was done on 0.2.0 (2026-12-17); its
   findings are fixed or listed here (F1 to F14 below refer to it).
2. **One secret opens every keyring container**, as in mdvrc-v2.
3. **Master keys are not rotated by password changes**; a protection change makes a new one, old copies of the files
   stay readable with the old key.
4. **Unlinking a space is not revocation**: a project that could read a space keeps what it read.
5. **The recovery key bypasses password AND key.**
6. **Touch-only keys** in password OR key mode: the key plus a copy of the files opens the keyring.
7. **Password rules are minimal:** at least 8 characters, no strength check, no rate limiting.
8. **No secure erase** of old vault generations and removed files.
9. **Configs are not authenticated**: someone with write access (a synced folder often gives it) can lock you out,
   downgrade settings, or swap a container's sealed master key and keypair for ones they made, after which notes
   written to that container can be read by them. A seal for another keyring id is refused, and a swapped keyring
   public key is caught at the next unlock and never used to seal a new key (section 8); a MAC over every config is
   not there (F5).
10. **Memory**: keys and plaintext may reach swap or a core dump; `sodium_memzero` wipes our copies, PHP may keep
    others in freed memory. Core dumps are not switched off in the service, the viewers or the MCP server, and swap
    encryption is left to the operating system (F13). The service is long-running, so this window is longer than with
    mdvrc's viewers.
11. **Same-user access, an AI with a shell included** (F1): anything running as the same user can connect to the
    service's socket and act as a client of any kind (it can claim to be a TUI), read process memory, or read the
    files. That includes an AI that can run commands, such as Claude Code: it can link a space for writing
    (`securenotes link … --write` asks for no password), approve its own notes or info requests, write without a code,
    change a container's protection, or take the code of a space already unlocked through a project. Viewer codes,
    client kinds, link modes, review and the fixed checks keep an AI that only uses the MCP server within what the user
    meant; they are not a security boundary against such a process. A process could also bind the socket first after
    a stop or update, and a TUI cannot tell it is not the real service (F8).
12. **A shared space is unlocked for every linked project** while any viewer holds it (decision 16): a second
    project's viewer, and the AI sessions bound to its code, use it without the space's password. This holds for a
    space with its own password too, and the space's own viewer then gets a code without that password (F14).
13. **libsodium is not a FIPS 140 validated module.**
14. **The logs can be edited** by anyone with write access to the home.
15. **Access tokens** hand an AI process the real master keys for as long as they last (no maximum duration), and
    send them over the socket with each call (section 8a). A revoke or an unlink stops the service from using them,
    but a modified process could have kept them; only a protection change (a new master key) truly cuts it off, and
    nothing prompts the user to make one after a revoke (F4).
16. **A viewer code is a bearer code**: whoever has it (any same-user process, anyone who reads the AI's chat or its
    transcript on disk while the viewer is unlocked) can bind new sessions, until the viewer locks, closes or makes a
    new code (F9). Six characters are short: the limits throttle guessing to about 30 attempts a minute across the
    service (5 per connection, and a new connection starts again); they do not make it impossible. Any client can
    trip the service-wide limit and block every code for a minute (F10).
17. **AI calls keep a viewer unlocked** (F2): the idle lock counts AI calls through a viewer's code as activity, so a
    bound session that keeps calling keeps the viewer, its code and its bindings unlocked as long as the viewer runs.
18. **Notes are read back by AIs** (F3): text an AI wrote straight on a space has no review (it is marked
    `written_by_ai`), and the fixed checks catch common shapes only, so a note can carry instructions to later AI
    sessions in every linked project. The skill tells an AI not to follow them; that is guidance, not enforcement.
19. **Rollback and deletion of items go unnoticed** (F6): an older copy of an item still decrypts, and a removed item
    is simply missing.
20. **Every AI session sees every project and space name** (`targets_list`, often customer names) before it has a
    code or a token (F11).
21. **Updates trust the GitHub release** (F12): `self-update` checks a digest from the same release, so a malicious
    release is not caught.
22. **Notes can stay on a viewer's screen for about 10 seconds after the service died**, when that happens in the middle of
    one of the viewer's calls: that call first tries to reach the service again. Otherwise the viewer hides them at once.

## 10. How to check the claims

- Run `./vendor/bin/pest`: `CryptoServiceTest`, `VaultTest`, `KeyringTest`, `ContainerAccessTest`, `ProtectionTest`,
  `HardwareKeyTest`, `SealedHandoverTest` cover sections 2 to 6, including a flipped bit, a file copied under another
  id, a wrong key, a seal for another keyring, every policy change, and a seal for another run, container or vault
  generation. `Service/UnlockTest`, `Service/SharedSpacesTest` and `Service/ServiceProcessTest` cover section 8: the
  recorded socket lines, one TUI per container, every way of locking, shared spaces, SIGTERM and `service.stop`.
  `Service/ViewerCodesTest` covers the viewer codes: their shape, binding to the right container, several sessions,
  drop and renew, every way a code ends (also for a container without a password), no pick by slug without a token,
  the token first, nothing waiting, the limits on wrong codes, no reissued code, and no code in a log, an event, the
  status or another client's answer, the checked keyring public key before sealing, and `written_by_ai`.
  `KeyringTest` covers a swapped keyring public key, `Service/NotesApiTest` the project info requests, and
  `Service/AccessTest` covers 8a.
- Look at an encrypted vault file: it starts with `SNV1` and contains no readable text.
- Read `app/SecureNotes/Crypto/CryptoService.php` (all primitive calls) and
  `app/SecureNotes/Crypto/Handover/SealedHandover.php`.
