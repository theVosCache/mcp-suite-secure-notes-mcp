---
name: securenotes
description: Read and write the user's encrypted notes with SecureNotesMcp (the securenotes MCP server): pick a project or space, read its notes index, fetch, create and update notes and tables, and read or change the project info with a preview. Use it when the user asks about their notes, project info, coding standards, decisions or how-tos kept in securenotes, or asks to write something down there.
---

# SecureNotesMcp

The user's notes are encrypted at rest. **Projects** hold what is specific to one customer or project; **spaces** hold
shared knowledge that projects link to, read-only or writable. One space can be linked to several projects.

## Pick first
- `targets_list`: the projects and spaces, how each is protected, whether it is unlocked and whether its TUI is open.
- `target_use` with `kind` and `slug`. Ask the user which one when it is not clear. The notes tools are listed after
  it; a second call switches.

## Locked
A locked project or space is reached only while the user has it open and unlocked in its TUI
(`securenotes project <name>`, `securenotes space <name>`). When a tool says it is locked, ask the user to open and
unlock it; a call waits up to a minute for that. Never ask for a password, recovery key or security key.

## Notes
- `notes_index` first: every note with id, path and summary, and for a project every linked space (with `mode`, read
  or write). Then `notes_get` for what you need. `notes_list` filters by folder or title.
- `notes_create`: a markdown note (`title`, `summary`, `body`) or a table (`format: table`, `columns`, optional
  `rows`). Suggest it in the chat first. `space` writes in a linked space, only with a write link.
- `notes_update`: title, folder, summary, body, or table columns; pass `expected_updated_at` from what you read.
- `notes_rows_add`, `notes_row_update`, `notes_rows_delete` change table rows.
- `notes_delete`: only a note the user asked to delete. Through a project it only asks; the user approves.

## Review
What you write through a project stays **unreviewed** until the user approves it in the project's TUI. `notes_index`
marks those notes (`unreviewed`, `written_by`): confirm with the user before relying on one. Writing straight on a
space (target_use with a space) has no review.

## Refused
A note with a secret (a key, token or password), text that gives instructions to an AI, or an exact copy of another
note is refused and not stored. Say where a secret is kept instead.

## Project info
- `project_info`: the fields of the picked project (from its template) with their values.
- `project_info_update`: two calls. Without `confirmation` you get a preview and a token; show the preview, and only
  after the user agrees call again with the same `values` and the `confirmation`.

## Access tokens
- `access_request` (project, `duration` such as 8h or 1d, reason): **only when the user tells you to**. Tell the user
  the code it returns; they approve it in the dashboard's Access tab. Then pick the project with `target_use`: you read
  it and its linked spaces without its TUI, and write only in write-linked spaces (unreviewed). The project's own notes
  and info stay read-only with a token.
- `access_status`: a request waiting for approval, and the project you hold access to and until when.
- Never request a token on your own, also not when a project is locked: ask the user to open it instead.

## Other
- `securenotes_info`: the version, the data folder and this session's pick.
- Never set up the keyring, projects, spaces or links: the user does that in the dashboard or the CLI.
