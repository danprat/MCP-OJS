<div align="center">

<h1>MCP OJS</h1>

<p>
  <strong>Native Model Context Protocol (MCP) server plugin for Open Journal Systems (OJS) 3.5</strong><br />
  Connect Claude Code, Codex, Cursor, VS Code, Gemini CLI, Claude Desktop, and any MCP client directly to your journal's full editorial, reviewer, and author workflows through <strong>145 tools</strong>.
</p>

<p>
  <a href="https://pkp.sfu.ca/ojs/"><img src="https://img.shields.io/badge/OJS-3.5.0.6%2B-brightgreen" alt="OJS 3.5.0.6+" /></a>
  <a href="version.xml"><img src="https://img.shields.io/badge/version-5.5.3.0-blue" alt="Version 5.5.3.0" /></a>
  <a href="#tool-reference"><img src="https://img.shields.io/badge/tools-145%20(100%20core%20%2B%2045%20bridges)-blueviolet" alt="145 Tools (100 core + 45 bridges)" /></a>
  <a href="https://modelcontextprotocol.io"><img src="https://img.shields.io/badge/MCP-2025--11--25-purple" alt="MCP 2025-11-25" /></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-lightgrey" alt="License GPL-3.0" /></a>
</p>

<p>
  <a href="#quick-start">Quick Start</a> ·
  <a href="#architecture--protocol">Architecture</a> ·
  <a href="#security-governance--audit">Security</a> ·
  <a href="#login-as-impersonation-reviewer--author-workflows">Login As</a> ·
  <a href="#resources--prompts">Resources & Prompts</a> ·
  <a href="#tool-reference">Tool Reference</a> ·
  <a href="#client-setup">Client Setup</a> ·
  <a href="#development-testing--ci">Development</a>
</p>

</div>

> [!NOTE]
> **MCP OJS** is maintained at [`danprat/MCP-OJS`](https://github.com/danprat/MCP-OJS) and builds on the work of [OJSBR](https://github.com/OJSBR/lorenzoOjsMcp). Inside OJS, the plugin directory is `plugins/generic/mcpOjs`, the admin menu appears under **Settings › MCP OJS**, and the extension hook is `McpOjs::tools`.

---

## Why MCP OJS?

MCP OJS embeds a stateless Streamable HTTP MCP server right inside OJS 3.5 — no middleware, no external database, and zero modifications to OJS core.

| Capability | Details |
| :--- | :--- |
| **145 Tools Across 18 Categories** | **100 core tools** covering editorial triage (`get_my_tasks`), submissions, decisions, peer review, reviewer & author self-service, discussions, publishing, galleys, issues, DOIs, users, settings, payments, stats, and plugins — plus **45 bridge tools** across **27 OJSBR ecosystem plugins**. |
| **Resources & Prompts** | Attach the files of submissions and the policies of a journal from the client's own menu, and start a decision letter or a reviewer invitation with a slash command. Same limits as the tools. |
| **Zero OJS Core Modifications** | Delegates directly to OJS 3.5 repositories, forms, decision steps, policies, and mailers (`Repo::publication()->publish()`, `AddParticipantForm`, reviewer forms, etc.) so emails, activity logs, and notifications stay identical to the UI. |
| **Per-Agent Scoped Credentials** | Issue as many named Bearer tokens (`ojsmcp_…`) as you need ("Codex – production", "Cloud – staging"). Each token is SHA-256 hashed at rest, scoped to specific journals and tools, and re-authorized live against OJS roles on every call. |
| **Preview-Before-Write Safety** | Every mutating tool (`✎`) validates through OJS core and returns a preview first (including planned emails and file promotions). Changes apply only when re-invoked with `confirm=true`. |
| **Login As & Blind-Review Isolation** | Optional opt-in impersonation for Site Administrators and Journal Managers (`login_as`/`logout_as` or per-call `actAs`), gated by `Validation::canAdminister()`, fail-closed expiry, and strict double-anonymous isolation. |
| **Privacy-First Audit Log** | Records every tool call, preview, denial, auth failure, and impersonation event (owner + acting user) with zero tokens, manuscript text, review comments, or email bodies stored. |
| **Streamable HTTP + SSE Progress** | Stateless JSON-RPC 2.0 (`2025-11-25`, `2025-06-18`, `2025-03-26`, `2024-11-05`) with live `notifications/progress` events over Server-Sent Events for long-running operations. |

---

## Compatibility & Requirements

| Application | Branch | Plugin Release | Tested On |
| :--- | :--- | :--- | :--- |
| OJS 3.5.x | [`stable-3_5_0`](../../tree/stable-3_5_0) *(default)* | `5.5.3.0` | OJS **3.5.0.6** (`pkp-lib 3_5_0-6`), PHP 8.2 / 8.3, MariaDB 11.4 / MySQL / PostgreSQL |

The first number of the version identifies the OJS line (`5.x` = OJS 3.5). OMP and OPS are not supported.

> [!IMPORTANT]
> **Minimum OJS version: `3.5.0.6`.** On older OJS 3.5 releases the plugin still installs and its management page opens, but it displays a warning, disables credential creation, and returns `ojs_unsupported` on every tool call until OJS is upgraded. Clients stay connected so agents can report the exact reason instead of appearing offline.

<details>
<summary>Upgrading from an earlier plugin name</summary>

Since `5.4.0.0`, the plugin is **MCP OJS** and its folder is `mcpOjs`. Sites that installed it under an earlier name (`lorenzoOjsMcp` or `ojsbrMcp`) keep their data:

1. Back up the database.
2. Install this plugin as a new plugin.
3. On install, it takes over the existing tables (all credentials and the full audit log) and settings, enables itself in the same journals, and turns the old plugin off.
4. Remove the old folder from `plugins/generic/` on your server.

The endpoint (`/api/v1/mcp`) and existing agent tokens stay unchanged. The old page URLs redirect to the new one, and tool hooks registered under the earlier names keep working. If `/api/v1/mcp` returns `404` right after upgrading, clear the data cache under **Administration › Clear Data Caches**.

</details>

---

## Quick Start

### 1. Install the Plugin

Choose one installation source:

- **GitHub Releases:** Download the `.tar.gz` archive from [Releases](../../releases).
- **GitHub Packages (GHCR):** Published on every push to `stable-3_5_0`:
  ```bash
  oras pull ghcr.io/danprat/mcp-ojs:3.5.latest
  ```
- **Package locally from source:**
  ```bash
  git archive --format=tar.gz --prefix="mcpOjs/" -o mcpOjs-5.5.3.0.tar.gz HEAD
  ```

Then install it into OJS:

- **Via OJS UI:** Go to **Settings › Website › Plugins › Upload a New Plugin** and upload the archive.
  - **Upgrading MCP OJS** (`5.4.0.0` or later): OJS refuses the upload of a plugin it already has. Open the arrow next to **MCP OJS (AI agents)** in the plugin list, choose **Upgrade**, and upload the archive there. Tokens keep working.
- **Via CLI:** Extract into `plugins/generic/` so the directory is **`plugins/generic/mcpOjs/version.xml`** (the folder name **must** be `mcpOjs` to match `version.xml`), then register it:
  ```bash
  php lib/pkp/tools/installPluginVersion.php plugins/generic/mcpOjs/version.xml
  ```

### 2. Enable & Issue a Credential

1. Enable **MCP OJS (AI agents)** in each journal that should expose MCP. Database tables are created automatically on install or first activation, and site-level enablement syncs automatically so the multi-journal endpoint works as soon as one journal turns it on.
2. Open **Settings › MCP OJS** (or click *Credentials and audit* on the plugin row).
3. Create a named credential, choose the allowed journals and tools (*Read only* and *Full editor* presets are included), optionally set an expiry date, and copy the `ojsmcp_…` token (**shown once**).

### 3. Connect an MCP Client

<a id="client-setup"></a>

| Endpoint | Scope |
| :--- | :--- |
| `https://journal.example.org/index.php/index/api/v1/mcp` | Multi-journal — all journals allowed by the credential (`journal` argument required) |
| `https://journal.example.org/index.php/{journal}/api/v1/mcp` | Single-journal — scoped to `{journal}` (`journal` argument optional) |

Store your token in an environment variable (`OJS_MCP_TOKEN`). The **Connect a client** tab inside OJS also generates these snippets with your journal's real URLs.

**Claude Code**

```bash
export OJS_MCP_TOKEN="ojsmcp_…"
claude mcp add --transport http ojs https://journal.example.org/index.php/index/api/v1/mcp --header "Authorization: Bearer $OJS_MCP_TOKEN"
```

**Codex** (`~/.codex/config.toml`)

```toml
[mcp_servers.ojs]
url = "https://journal.example.org/index.php/index/api/v1/mcp"
bearer_token_env_var = "OJS_MCP_TOKEN"
```

**Cursor, VS Code, Windsurf & Gemini CLI** (`mcp.json` / `settings.json`; Gemini CLI uses `httpUrl` instead of `type` + `url`)

```json
{
  "mcpServers": {
    "ojs": {
      "type": "http",
      "url": "https://journal.example.org/index.php/index/api/v1/mcp",
      "headers": {
        "Authorization": "Bearer ${OJS_MCP_TOKEN}"
      }
    }
  }
}
```

**claude.ai, Claude Desktop & Claude mobile** (custom connector)

Add it once at [claude.ai/customize/connectors](https://claude.ai/customize/connectors); it then works in the web, desktop and mobile apps. On Team and Enterprise plans an owner adds it in the organization settings.

1. Choose **Add** › **Add custom connector** and enter the endpoint URL from the table above.
2. Give the token as a fixed credential, not OAuth. Depending on what the dialog shows:
   - **Sign-in method** › **API key**: paste the token alone and set **Send as** to **Authorization: Bearer**, which adds the word `Bearer`.
   - **No sign-in** with **Request headers**: name `Authorization`, value `Bearer ojsmcp_…`, with the word `Bearer`.
3. Choose **Add**, then ask Claude for your journals to check the connection.

- **OJS must be reachable from the internet on port 443 (HTTPS).** The connection comes from Anthropic's servers, not from your computer. For an OJS on `localhost` or a private network, use Claude Code or `mcp-remote` below.
- **On Team and Enterprise, everyone who uses the connector shares this token**, and so the OJS account behind it. Use a credential with only the journals and tools all of them may use, and leave Login As off unless all of them may act as others.
- To change the token, remove the connector and add it again.

See Anthropic's [guide to custom connectors](https://claude.com/docs/connectors/custom/remote-mcp); labels may change.

<details>
<summary>Claude Desktop with a local or private OJS (<code>mcp-remote</code>)</summary>

[`mcp-remote`](https://www.npmjs.com/package/mcp-remote) runs on your computer, so it reaches what your computer reaches. It needs Node.js. In `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "ojs": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "https://journal.example.org/index.php/index/api/v1/mcp",
        "--header",
        "Authorization:Bearer ${OJS_MCP_TOKEN}"
      ],
      "env": {
        "OJS_MCP_TOKEN": "ojsmcp_…"
      }
    }
  }
}
```

</details>

**Verify with `curl`**

```bash
curl -s https://journal.example.org/index.php/index/api/v1/mcp \
  -H "Authorization: Bearer $OJS_MCP_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"list_submissions","arguments":{"journal":"myjournal","view":"needs-editor"}}}'
```

**Verify with the official MCP TypeScript SDK** ([`tools/dev/sdk-client.mjs`](tools/dev/sdk-client.mjs))

```bash
npm i @modelcontextprotocol/sdk
OJS_MCP_URL=https://journal.example.org/index.php/index/api/v1/mcp OJS_MCP_TOKEN=ojsmcp_… node tools/dev/sdk-client.mjs
```

<details>
<summary>Optional: Enable PDF & Word Text Extraction (Recommended)</summary>

`get_submission_file` with `format: "text"` lets an agent read manuscripts, review files, and revisions without downloading them. It reuses the same full-text helper programs configured for OJS search, which are **off by default**. Out of the box, only plain text, HTML, and XML (including JATS) can be extracted; PDF and Word files return `no_text`, forcing the agent to download the file via `format: "file"`.

1. Install the converters on your OJS server (or inside the OJS container):
   - **Debian / Ubuntu:** `apt install poppler-utils docx2txt antiword`
   - **AlmaLinux / RHEL:** `dnf install poppler-utils` (install `docx2txt` and `antiword` from EPEL or manually)
2. Add the helper paths to the `[search]` section of `config.inc.php`:

```ini
[search]
; PDF
index[application/pdf] = "/usr/bin/pdftotext -enc UTF-8 -nopgbrk %s - | /usr/bin/tr '[:cntrl:]' ' '"
; Word (.docx)
index[application/vnd.openxmlformats-officedocument.wordprocessingml.document] = "/usr/bin/docx2txt %s -"
; Word 97-2003 (.doc)
index[application/msword] = "/usr/bin/antiword %s"
```

- Verify each binary path with `which pdftotext` (`docx2txt`, `antiword`).
- This setting applies site-wide across all journals and improves OJS's built-in search. To index previously uploaded files, run `php tools/rebuildSearchIndex.php`.

</details>

<details>
<summary>Troubleshooting: Stripped <code>Authorization</code> Headers (Apache / PHP-FPM)</summary>

Some Apache / PHP-FPM setups strip the `Authorization` header before PHP sees it. Either:

- Send the token in the `X-MCP-Token: <token>` header instead, **or**
- Preserve the header in `.htaccess`:

```apache
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
```

</details>

### 4. Add the Journal Management Skill (optional)

[`skills/kelola-jurnal-ojs`](skills/kelola-jurnal-ojs) is a Claude skill, written in Indonesian, for running a journal with these tools: daily check, screening, reviewers, decisions, publishing, DOIs and accounts. It adds what the tool descriptions do not say: the order of the work, when to just do it and when to ask, and what must not reach authors or reviewers.

- **Claude Code:** `cp -r skills/kelola-jurnal-ojs ~/.claude/skills/`
- **Claude apps:** zip the folder `kelola-jurnal-ojs` and upload it where you manage your skills.

Its script `scripts/kirim_berkas.py` uploads files without passing them through the conversation. It needs Python 3 and the environment variables `OJS_MCP_URL` and `OJS_MCP_TOKEN`. The skill is not part of the plugin package. See [`skills/README.md`](skills/README.md) (in Indonesian) for setup and examples.

---

## Architecture & Protocol

```mermaid
flowchart TD
    A["MCP Client (Claude Code, Codex, Cursor, SDK)"] -->|"POST [index.php]/index/api/v1/mcp (Bearer ojsmcp_...)"| B["McpController (Streamable HTTP / JSON-RPC 2.0)"]
    B --> C["1. SHA-256 Token Lookup (not revoked or expired)"]
    C --> D["2. Owner Account Check (exists and not disabled)"]
    D --> E["3. Optional Login As (login_as or actAs + canAdminister)"]
    E --> F["4. Journal Scope (credential ∩ plugin enabled ∩ acting role)"]
    F --> G["5. Tool Scope (credential ∩ tool roles ∩ acting roles)"]
    G --> H["6. Submission & Stage Access (editorial, author, or review assignment)"]
    H --> I["7. OJS Core Policies (DecisionAllowedPolicy, canEditPublication, QueriesAccessHelper, blind-review)"]
    I --> J["8. Execute via OJS Core Repositories & Forms"]
    J --> K["Write Audit Entry (owner + acting_user_id, no tokens or content)"]
    K --> L["Return application/json or SSE Stream (notifications/progress)"]
```

- **Transport:** Stateless Streamable HTTP (no `Mcp-Session-Id`). JSON-RPC 2.0 batches are accepted. Server-initiated `GET` streams are not offered (`405`), as permitted by the MCP specification.
- **Methods:** `initialize`, `ping`, `tools/list`, `tools/call`, `resources/list`, `resources/templates/list`, `resources/read`, `prompts/list`, `prompts/get`.
- **Protocol Revisions:** `2025-11-25`, `2025-06-18`, `2025-03-26`, and `2024-11-05`.
- **Server-Sent Events (SSE):** When the request's `Accept` header includes `text/event-stream`, responses stream over SSE. If `params._meta.progressToken` is supplied, the server emits `notifications/progress` events during execution (text extraction, DOI assignment and deposit, issue publication) followed by the final JSON-RPC response.
- **Filtered Discovery:** `tools/list` exposes only the tools enabled on the credential that the active account can run in at least one permitted journal. Every call is still re-authorized independently.
- **Extensibility:** Other OJS plugins can add or remove tools via the `McpOjs::tools` hook.

---

## Security, Governance & Audit

### Credential Access Matrix

Manage credentials under **Settings › MCP OJS** (or *Credentials and audit* in the plugins list).

| Role | Can View | Can Do |
| :--- | :--- | :--- |
| **Site administrator** | Every credential and all audit entries | Create (any journal with the plugin enabled), revoke any credential; delete audit entries |
| **Journal manager** | Credentials containing their journal, their own credentials, and their journal's audit log | Create for journals they manage; revoke credentials whose journals they all manage; **remove their journal** from any credential |
| **Section editor / assistant** | Their own credentials and audit entries | Create credentials for themselves — only if enabled by the journal in *Settings* |

- **Token format:** `ojsmcp_` + 256 random bits (base64url). Shown **once** on creation (never in URLs); only the **SHA-256** hash is stored. The management table displays a short hint (`ojsmcp_AbCd…wxyz`).
- **Immediate revocation:** Revoking a credential takes effect on the very next call and affects only that credential. Revoked entries remain visible and audited.
- **Header support:** Accepts `Authorization: Bearer <token>` and `X-MCP-Token: <token>`.

### Preview-Before-Write Confirmation (`confirm=true`)

With **confirmation** enabled (on by default), every `✎` tool runs OJS validation (`Repo::decision()->validate()`, `validatePublish()`, etc.) and returns a preview instead of mutating data:

```json
{
  "preview": true,
  "applied": false,
  "summary": "Record the decision \"Send for Review\" on submission 2.",
  "plan": {
    "emails": [{ "step": "notifyAuthors", "recipients": ["…"], "subject": "…", "body": "…" }],
    "promoteFiles": { "…": "…" }
  },
  "next": "Nothing was changed. Show this to the person; if they approve, call record_decision again with the same arguments and confirm=true."
}
```

Only repeating the call with `confirm=true` applies the change. All tools also expose MCP `readOnlyHint` and `destructiveHint` annotations so clients like Claude Code and Codex can prompt for user approval. Turning confirmation off is intended for supervised automation only.

### Login As (Impersonation), Reviewer & Author Workflows

A single **Site Administrator** or **Journal Manager** credential with **Allow Login As (impersonation)** enabled (off by default) can act as any administrable user in OJS (reviewers, authors, editors, copyeditors) using either mode:

- **Stateful session:** `login_as(userId | username, durationMinutes?)` and `logout_as()` (defaults to **60 minutes**, max **480 minutes**; inspect with `whoami`). Because the session is bound to the credential, every client sharing that token switches account — use one credential per client, or prefer `actAs`.
- **Per-call override:** Pass `actAs: "<userId or username>"` to any tool call without altering the credential's active session. Values matching one user's ID and another user's username are rejected (`ambiguous_user`). In `login_as`, `userId` and `username` are separate arguments and `username` is never interpreted as a numeric ID.

> [!IMPORTANT]
> **Fail-closed expiry:** If a Login As session expires, or if the target user is disabled, removed, or can no longer be administered, subsequent calls fail with `impersonation_expired` instead of silently falling back to the credential owner. Call `logout_as` to return to the owner, `login_as` to start a new session, or supply `actAs`.

Security guarantees:

- **Core authorization:** Every impersonation target is verified on every call with `Validation::canAdminister($targetId, $ownerId)`. Disabled accounts, site administrators (for non-admin managers), and users outside a manager's journals are refused.
- **No privilege escalation:** Acting as a reviewer or author unlocks only the journals, submissions, and tools that target account actually holds.
- **Blind-review isolation:** Double-anonymous reviewer tools never expose author identities or `uploaderUserId`. Author tools never expose confidential editor-only comments (`viewable=false`), excluded review form elements (`included=false`), non-viewable attachments, or reviewer identities on non-open reviews.
- **Dual-actor audit trail:** Both the credential owner (`user_id`) and effective acting account (`acting_user_id`) are recorded, along with `impersonation.start` and `impersonation.stop` events.

Shared discussion tools (`list_discussions`, `get_discussion`, `create_discussion`, `reply_discussion`, `set_discussion_status`) are also available to authors via `QueriesAccessHelper` so authors can reply directly to revision, copyediting, and proofreading discussions.

### Audit Log & Rate Limits

Open **Settings › MCP OJS › Audit log** (filterable by credential, result, tool, and date range).

- **Events logged:** Tool calls (`success`, `preview`, `denied`, `invalid`, `error`, `limited`), rejected authentication (`unauthenticated`: missing/invalid/revoked/expired token, disabled account), Login As transitions (`impersonation.start`, `impersonation.stop`), and credential lifecycle changes (created, revoked, journal removed).
- **Recorded metadata:** Timestamp, credential, owner account, acting account (`acting_user_id`), acting manager (credential changes), journal, tool, submission ID, result, error code, IP, user agent, duration, and **identifiers/options only** (`journal`, `submissionId`, `decision`, `reviewAssignmentId`, `actAs`, `targetUserId`, `recommendation`, `saveDraft`, `confirm`, etc.).
- **Never recorded:** Tokens, titles, abstracts, messages, review comments, decline reasons, email bodies, or file contents. Anything shaped like a token is redacted. Entries have no foreign keys and outlive revoked credentials, deleted users, and removed journals.
- **Deleting entries:** Site administrators can delete the entries of the current filter, across every journal, after confirming the count. Entries of the last 24 hours are kept (the rate limit counts them), and each deletion is recorded as `audit.purge` (who, which filter, how many), an entry that cannot be deleted here. There is no MCP tool for this, so an agent cannot erase its own trail.
- **Site-wide defaults:** **120 tool calls/minute** per credential and **20 MB** maximum file size read/uploaded by file tools (both configurable by site administrators in *Settings*).

---

## Resources & Prompts

Tools are for the agent to call; resources and prompts are for the person to pick. How they look depends on the client: Claude Code lists resources after `@` and prompts after `/` (`/mcp__ojs__decision_letter`). Clients without them lose nothing, since the tools do the same.

| Resource | Address | Needs |
| :--- | :--- | :--- |
| Files of submissions | `ojs://{journal}/submissions/{submissionId}/files/{fileId}` | `list_submissions`, `list_submission_files`, `get_submission_file` |
| Policies of a journal, as Markdown | `ojs://{journal}/policies` | `get_journal_settings` (managers) |

| Prompt | Arguments | What it does |
| :--- | :--- | :--- |
| `decision_letter` | `submissionId`, `decision`, `notes`, `language`, `journal` | Writes the letter to the authors from the reviews and records the decision you gave. Without `decision` it proposes one and records nothing. |
| `reviewer_invitation` | `submissionId`, `reviewer`, `agreed`, `reviewDueDate`, `notes`, `language`, `journal` | Checks the reviewer you name for conflicts and assigns them with the message. Without `reviewer` it suggests people and invites nobody. `agreed=yes` is for someone who already said yes. |

- **Same limits as the tools.** Reading a resource is a call of the tool in the table: the token, the roles of the account, the rate limit and the audit log apply. A token without those tools gets neither listed. Existing tokens need no change.
- **Only the submission number is required.** `journal` is needed when the token has more than one.
- **What others wrote never goes into a prompt.** A prompt reaches the agent as your own words, so it holds no text of manuscripts or reviews; the agent reads those with the tools, as material.

---

## Tool Reference

Legend: `✎` changes OJS (preview first, then `confirm=true`) · `⚠` sensitive action (decisions, removals, publishing, bulk sends).

Output fields use stable English names (`submissionId`, `stage` as a word, multilingual fields as `{locale: value}` maps). Full parameter schemas and descriptions are exposed dynamically through `tools/list`.

### Category Overview (145 Tools)

| Group | Categories | Tools |
| :--- | :--- | :---: |
| **Journal & Impersonation** | `journal` (2), `impersonation` (3) | **5** |
| **Editorial Triage, Submissions & Workflow** | `submissions` (14), `workflow` (4) | **18** |
| **Peer Review — Editorial Management** | `review` (10) | **10** |
| **Reviewer & Author Workflows** | `reviewer` (6), `author` (8) | **14** |
| **Discussions, Publications & Files** | `discussions` (5), `publication` (7), `files` (8) | **20** |
| **Issues & DOIs** | `issues` (6), `dois` (4) | **10** |
| **Users, Settings, Payments, Stats & Plugins** | `users` (8), `settings` (4), `payments` (4), `stats` (2), `plugins` (5) | **23** |
| **OJSBR Ecosystem Plugin Bridges** | `ojsbr` (27 plugins) | **45** |
| **Total** | **18 categories** | **145** |

### Core Tools (100)

<details>
<summary><strong>Journal & Impersonation</strong> (5 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| journal | `list_journals` |  | Journals this credential can use now, with the roles of the bound OJS account in each. Use the "path" as the "journal" argument of the other tools. |
| journal | `get_journal` |  | Settings of a journal an editor works with: sections, user groups (for assigning participants), file types (genres), review defaults, languages and contact. |
| impersonation | `whoami` |  | Show the credential owner, active Login As account, expiry, and effective journals with roles. |
| impersonation | `login_as` | ✎ | Switch this credential to act as another administrable OJS user (reviewer, author, editor...). Enforces `Validation::canAdminister()`. |
| impersonation | `logout_as` | ✎ | End the active Login As session and return to the credential owner account. |

</details>

<details>
<summary><strong>Editorial Triage, Submissions & Workflow</strong> (18 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| submissions | `get_my_tasks` |  | What waits for the account now, most pressing first: late reviews, submissions without an editor, reviews and revisions received, decisions due, discussions to answer, DOI problems; for reviewers and authors (also with `actAs`), their own reviews and revisions. Each group has the total, its oldest items and the tools for the next step. |
| submissions | `list_submissions` |  | Submissions of a journal visible to the account, paginated. "view" gives exactly the lists of the editorial dashboard (e.g. needs-editor, reviews-overdue, revisions-submitted); the other filters narrow it. Returns itemsMax (total after filters) and items. |
| submissions | `get_submission` |  | Editorial metadata of a submission: current version (title, abstract, keywords, authors, section, issue, license, DOI, galleys) and the list of its versions. |
| submissions | `get_submission_workflow` |  | Where a submission is in the workflow: stage, status, review rounds, decisions taken, participants of each stage, the stages the account works on, and the decisions the account may record now. |
| submissions | `check_submission_requirements` |  | Run the checks OJS makes when a submission is submitted (required metadata, languages, files, contributors), including those added by plugins such as requiredAuthorMetadata and requiredMultilingualMetadata, and list what is missing. Editors may be exempt from some plugin rules. |
| submissions | `delete_draft_submission` | ✎⚠ | Delete for good a submission the author never submitted. |
| submissions | `update_submission_dates` | ✎ | Correct `dateSubmitted` and/or `dateLastActivity` of a submission (managers only; no future dates; `syncLogs` aligns `event_log`/`email_log` by default; `logEvent=false` by default; pass `logEvent=true` to also log in OJS `event_log`; MCP audit log always records). |
| submissions | `get_submission_history` |  | The activity log of a submission (assignments, decisions, files, emails sent), newest first, with `logId` on each entry. Pass `includeEmails=true` to also list sent email log entries (`email_log`). Restricted to deciders (managers and section editors). |
| submissions | `update_event_log_date` | ✎ | Correct `dateLogged` of an activity log entry (`event_log`) of a submission (managers only; no future dates; recorded in MCP audit log only). |
| submissions | `update_email_log_date` | ✎ | Correct `dateSent` of a sent email log entry (`email_log`) of a submission (managers only; no future dates; recorded in MCP audit log only). |
| submissions | `delete_event_log` | ✎⚠ | Delete for good one activity log entry (`event_log`) of a submission; the decision, file or assignment it tells about stays (managers only; recorded in MCP audit log only). |
| submissions | `delete_email_log` | ✎⚠ | Delete for good one sent email log entry (`email_log`) of a submission. Decision letters disappear from the author's page and decline messages from the review page; the result warns about it (managers only; recorded in MCP audit log only). |
| submissions | `create_event_log` | ✎ | Create an activity log entry (`event_log`) on a submission (for example, to record an offline editorial action or restore missing history). Does not change `dateLastActivity`; future `dateLogged` and a `message` over 65,535 bytes refused (managers only; recorded in MCP audit log only, without message text). |
| submissions | `create_email_log` | ✎ | Record a sent email log entry (`email_log`, plus `email_log_users` when `recipientUserIds` are given) on a submission. Does **not** send an actual email. With decision or reviewer-decline `eventType` values, OJS displays the entry on the author or review page (warned in preview and result); future `dateSent` and a `body` or address list over 65,535 bytes refused (managers only; recorded in MCP audit log only, without email text or addresses). |
| workflow | `record_decision` | ✎⚠ | Record an editorial decision on a submission (send to review, request revisions, accept, decline, send to production, recommendations...). The decision must belong to the current stage; get_submission_workflow lists the ones the account may take now. Sends the decision emails of the journal unless skipped, and copies the selected files to the next stage. |
| workflow | `assign_participant` | ✎ | Assign a user to a submission in a user group (editor, section editor, copyeditor, layout editor, proofreader...) or change the options of an existing assignment. The user must belong to the user group, and the group must take part in the stage. Optionally sends the user a message (opens a discussion). |
| workflow | `remove_participant` | ✎⚠ | Remove a participant assignment (stageAssignmentId from get_submission_workflow). |
| workflow | `update_decision_date` | ✎ | Correct the `dateDecided` of an editorial decision (managers only; no future dates; `syncLogs` aligns `event_log`/`email_log` by default; `logEvent=false` by default; pass `logEvent=true` to also log in OJS `event_log`; MCP audit log always records). |

</details>

<details>
<summary><strong>Peer Review — Editorial Management</strong> (10 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| review | `list_reviews` |  | Review rounds of a submission and, in each, the reviewers with status, method, dates (assigned, notified, confirmed, response due, review due, completed, considered, acknowledged, reminded, rated, cancelled), recommendation and whether the editor has confirmed the review. |
| review | `get_review` |  | A review: recommendation, comments for author and editor, review form answers, competing interests and attached files. |
| review | `search_reviewers` |  | Reviewers of the journal with their workload and history (active, overdue and completed reviews, declined, average days, last assignment, rating) and review interests. Excludes people already reviewing the submission when submissionId is given. |
| review | `assign_reviewer` | ✎ | Invite a reviewer to the current review round, with due dates, review method, the review files they may see and the request email (journal template unless replaced). |
| review | `update_review_assignment` | ✎ | Change the due dates, review method, review form or visible files of a review assignment (the reviewer is notified when dates or method change). |
| review | `remind_reviewer` | ✎ | Send the reviewer a reminder (REVIEW_REMIND template unless replaced). |
| review | `unassign_reviewer` | ✎⚠ | Cancel a review the reviewer accepted, or remove an invitation not yet answered. Notifies the reviewer unless sendEmail=false. |
| review | `reinstate_reviewer` | ✎ | Reinstate a cancelled review. Notifies the reviewer unless sendEmail=false. |
| review | `confirm_review` | ✎ | Mark a review as read and considered by the editor (as the "Confirm" button does), optionally rating the reviewer (1-5), and optionally thank the reviewer by email. |
| review | `update_review_dates` | ✎ | Correct review history and due dates without emailing the reviewer (managers only; future dates refused for history, allowed for due dates; `syncLogs` aligns `event_log`, `email_log`, and review comments by default; `logEvent=false` by default; pass `logEvent=true` to also log in OJS `event_log`; MCP audit log always records). |

</details>

<details>
<summary><strong>Reviewer & Author Workflows</strong> (14 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| reviewer | `reviewer_list_assignments` |  | List review assignments of the active reviewer account with status, deadlines, round, method, and anonymized submission title. |
| reviewer | `reviewer_get_assignment` |  | Full review assignment details: submission metadata (author hidden unless open review), guidelines, review form, comments, assigned review files, and attachments. |
| reviewer | `reviewer_get_file` |  | Extract text or download (base64) an assigned review file or the reviewer's own attachment. |
| reviewer | `reviewer_respond_request` | ✎ | Accept or decline a pending review invitation, optionally declaring competing interests or decline reason; updates round status and notifies editors. |
| reviewer | `reviewer_upload_attachment` | ✎ | Upload a file attached to a review assignment (optionally visible to the author). |
| reviewer | `reviewer_submit_review` | ✎ | Save a draft or submit a completed review with recommendation, comments for author and editor, confidential editor-only comments, and review form answers. |
| author | `author_list_submissions` |  | List submissions where the active user is assigned as Author, including review round status and whether revisions are requested. |
| author | `author_get_submission` |  | Author-safe view of a submission: metadata, versions, accessible files, and review rounds with viewable comments/form answers/attachments only (reviewer identity hidden unless open review). |
| author | `author_create_submission` | ✎ | Create a new submission as the active author (with optional contributors and files) and submit it immediately or save as a draft. |
| author | `author_upload_submission_file` | ✎ | Add a manuscript file to a draft (a submission not submitted yet). |
| author | `author_submit_submission` | ✎ | Submit a draft, after the checks OJS makes; what is missing is listed instead. |
| author | `author_upload_revision` | ✎ | Upload a revised manuscript file to the current review round requesting revisions, transition the round to Revisions Submitted, and update editor notifications. |
| author | `author_get_file` |  | Extract text or download (base64) an author-accessible submission file, viewable review attachment, or discussion attachment. |
| author | `author_update_metadata` | ✎ | Update metadata of an unpublished version when OJS permits the author to edit (draft or editor-granted metadata permission). |

</details>

<details>
<summary><strong>Discussions, Publications & Files</strong> (20 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| discussions | `list_discussions` |  | Discussions visible to the account: subject, stage, participants, number of messages, open or closed, last activity and who wrote last. With `submissionId`, those of the submission; without it, those of the whole journal (open ones by default, most recent first, paged). `awaitingReply=true` lists the open discussions the account takes part in whose latest message is from someone else. |
| discussions | `get_discussion` |  | All messages of a discussion, with author, date and attached files. |
| discussions | `create_discussion` | ✎ | Start a discussion on a stage of a submission with participants of that stage (editors, authors, copyeditors...). Each participant is notified by email. |
| discussions | `reply_discussion` | ✎ | Add a message to a discussion; the other participants are notified by email. Replying to a closed discussion reopens it. |
| discussions | `set_discussion_status` | ✎ | Close or reopen a discussion. |
| publication | `update_publication_metadata` | ✎ | Change the metadata of a version (title, abstract, keywords, section, pages, license, references...). Also of a published version, with a warning: readers see it at once and its DOI needs a new deposit. |
| publication | `update_contributor` | ✎ | Change a contributor (author) of a version, also a published one: names, affiliations, email, country, URL, biography, competing interests, listing in browse. |
| publication | `add_contributor` | ✎ | Add a co-author or other contributor to a version, also a published one, at a given place in the order of authors. |
| publication | `remove_contributor` | ✎⚠ | Remove a contributor from a version, also a published one. |
| publication | `publish_publication` | ✎⚠ | Publish a version, or schedule it in an unpublished issue. Pass issueId to assign the issue first. OJS checks its publishing requirements (issue, section, required metadata) and reports what is missing. |
| publication | `unpublish_publication` | ✎⚠ | Take a published or scheduled version off the site (it returns to unpublished). |
| publication | `create_publication_version` | ✎ | Create a new version of a published submission, to correct its metadata or files. The participants are notified. |
| files | `list_submission_files` |  | Files of a submission the account may read, by file stage (submission, review_file, review_revision, final, copyedit, production_ready, proof...), with name, type, size, genre and uploader. |
| files | `get_submission_file` |  | Contents of a submission file: "text" extracts the text (PDF, Word, HTML, XML, plain text) with the parsers OJS uses for search; "file" returns the file itself (base64) up to the size limit. |
| files | `upload_submission_file` | ✎ | Upload a file to a file stage of a submission (e.g. a copyedited version, a production-ready file, a file for review). Content in base64. |
| files | `create_galley` | ✎ | Add a galley (PDF, HTML, XML...) to a version in production, with an uploaded file (base64) or a remote URL. |
| files | `update_galley` | ✎ | Replace the file of a galley, or change its label or language, also in a published version, with a warning: readers get the new file at once. |
| files | `delete_galley` | ✎⚠ | Delete a galley from one version. Other versions keep theirs. |
| files | `delete_submission_file` | ✎⚠ | Delete a file uploaded by mistake, also from a draft. |
| files | `update_submission_file_dates` | ✎ | Correct `createdAt` and/or `updatedAt` (or both via `date`) of a submission or revision file (managers only; no future dates; `syncLogs` aligns `event_log` and revision `email_log` by default; `logEvent=false` by default; pass `logEvent=true` to also log in OJS `event_log`; MCP audit log always records). |

</details>

<details>
<summary><strong>Issues & DOIs</strong> (10 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| issues | `list_issues` |  | Issues of the journal (published, future or both), newest first, with volume, number, year, title and dates. |
| issues | `get_issue` |  | An issue with its table of contents: sections and, in each, the articles (submission ID, title, authors, pages, status). |
| issues | `create_issue` | ✎ | Create a future (unpublished) issue. |
| issues | `update_issue` | ✎ | Change the volume, number, year, title, description or date of an issue. |
| issues | `delete_issue` | ✎⚠ | Delete a future issue created by mistake. Refused when published or not empty. |
| issues | `publish_issue` | ✎⚠ | Publish a future issue: it becomes the current issue and every article scheduled in it goes online. Readers are not notified by this tool. |
| dois | `list_dois` |  | DOIs of the articles of the journal with their deposit state (unregistered, submitted, registered, error, stale), the registration agency configured and the DOI prefix. Filter by state or submission. |
| dois | `assign_dois` | ✎ | Create the DOIs of submissions (article, and galleys when enabled) with the journal's DOI prefix and suffix pattern. |
| dois | `deposit_dois` | ✎⚠ | Deposit the DOIs of published submissions with the registration agency configured for the journal. The deposit runs as a queued job; list_dois shows the state (submitted, then registered or error). |
| dois | `mark_dois` | ✎ | Mark the DOIs of published submissions as registered (deposited outside OJS), unregistered, or stale (metadata changed, needs a new deposit). |

</details>

<details>
<summary><strong>Users, Settings, Payments, Stats & Plugins</strong> (23 tools)</summary>

| Category | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| users | `search_users` |  | People with a role in the journal, by name, email or user group, with their user groups (to pick userId and userGroupId for assign_participant). |
| users | `get_user` |  | A user of the journal: names, email, affiliation, ORCID, country, review interests, the user groups the person has in this journal (with dates), whether the account is disabled, registration and last login. |
| users | `invite_user` | ✎ | Invite a person to one or more user groups of the journal with the OJS invitation flow: the person receives an email and accepts (creating an account if needed). Give an email for someone new, or userId for an existing account. |
| users | `create_user` | ✎ | Create an account at once, with user groups of the journal (author, reviewer, section editor, journal editor...). OJS emails the person the username and a random password, to be changed at the first login; the agent never sees it. With `sendEmail=false` nothing is sent, and the person sets a password with *Forgot your password?*. |
| users | `assign_user_roles` | ✎ | Add an existing account to user groups of the journal directly (no invitation), e.g. make a registered user a reviewer. |
| users | `remove_user_roles` | ✎⚠ | End the membership of a user in user groups of the journal (the history of past roles is kept, as in OJS 3.5). |
| users | `set_user_status` | ✎⚠ | Disable an account (the person can no longer log in) or enable it again. Only for accounts the bound account may administer. |
| users | `update_user` | ✎ | Change the profile of an account: names, email, affiliation, country, ORCID URL, phone, biography, review interests. Only for accounts the bound account may administer. |
| settings | `get_journal_settings` |  | The editable settings of the journal: names and description, about, author and review guidelines, submission checklist, policies (copyright, privacy, open access, competing interests), contact and support, ISSN, publisher, review defaults, license, whether submissions are open, languages of submissions. |
| settings | `update_journal_settings` | ✎ | Change settings of the journal, also the languages of submissions (only the keys given; multilingual texts replace the given locales). Validated by OJS as in the settings forms. |
| settings | `create_section` | ✎ | Create a section of the journal. |
| settings | `update_section` | ✎ | Change a section (sectionId from get_journal): titles, policy, open or closed to submissions, peer review, abstract word limit. |
| payments | `get_payment_settings` |  | Whether payments are on, the currency, each fee (publication, article and issue purchase, membership) and the payment method plugin configured. |
| payments | `update_payment_settings` | ✎ | Turn payments on or off, change the currency (ISO 4217) and the fees. |
| payments | `list_payments` |  | Completed payments of the journal, newest first: type, amount, currency, who paid, what for (submission, issue...), date and payment method. |
| payments | `set_publication_fee_status` | ✎ | Record the publication fee of a submission as paid, waived or unpaid (as the Payment tab of the workflow). Needs the publication fee to be on. |
| stats | `get_editorial_stats` |  | Editorial activity of the journal in a period: submissions received, accepted, declined, published, days to first decision and to accept or decline, acceptance and rejection rates. |
| stats | `get_publication_stats` |  | Views of abstracts and downloads of galleys in a period: the most read articles, or one article when submissionId is given. |
| plugins | `list_plugins` |  | Installed plugins (generic, blocks, themes, import/export, DOI and payment...) with whether each is on in the journal, its version and description, and the MCP tools that work with it. |
| plugins | `set_plugin_enabled` | ✎⚠ | Turn a plugin on or off in the journal, as the plugins list does. |
| plugins | `get_plugin_settings` |  | The settings a plugin keeps for the journal (secrets are hidden), and the settings a plugin bridge documents. |
| plugins | `update_plugin_settings` | ✎ | Change settings of a plugin for the journal: keys the plugin already uses (same type) or keys its bridge documents. Secrets cannot be set through MCP. |
| plugins | `set_active_theme` | ✎⚠ | Change the theme of the journal (a theme plugin from list_plugins category themes). |

</details>

### OJSBR Ecosystem Plugin Bridges (45 Tools Across 27 Plugins)

- **Any installed plugin** can be inspected and configured via `list_plugins`, `set_plugin_enabled`, `get_plugin_settings`, `update_plugin_settings`, and `set_active_theme`. Secrets (passwords, tokens, API keys — including inside JSON values) are never exposed or writable through MCP; only existing keys (matching type) or documented bridge keys can be modified.
- **Dynamic plugin bridges:** Bridge tools appear in `tools/list` and execute **only** where the corresponding plugin is installed and enabled. They invoke the plugin's own classes so its rules, checks, and emails remain authoritative. On the credential form, they are grouped under *OJSBR plugins*.
- **Documented settings** are also included for presentational plugins (metrics badges, Crossmark, keyword cloud, ORCID options, required metadata, coauthor alert, home HTML blocks, visitor map, and the `ojsbr` / `ojsbrAmplitude` themes) so agents can configure keys before a plugin has stored defaults.

<details>
<summary><strong>All OJSBR Plugin Bridge Tools</strong> (45 tools across 27 plugins)</summary>

| Plugin | Tool | Flags | Description |
| :--- | :--- | :---: | :--- |
| [blindReviewGuard](https://github.com/OJSBR/blindReviewGuard) | `blind_review_check` |  | scan the review files of a submission (or one file) for anything that identifies the authors, with the journal's checks. Read-only: no file is changed. |
| [blindReviewGuard](https://github.com/OJSBR/blindReviewGuard) | `blind_review_history` |  | the findings and cleanings the plugin recorded in the activity log of a submission. |
| [citations](https://github.com/OJSBR/citations) | `article_citations` |  | the number of citations and the citing works of an article (by submissionId or DOI), from Crossref Cited-by, Scopus and Europe PMC as configured for the journal. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_sync` | ✎ | make the co-authors of a submission participants of its workflow (finds or creates accounts, enrols them as authors, assigns them, emails them). dryRun=true reports what would happen. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_log` |  | what the plugin did for the co-authors of a submission (or of the journal): account created, assignment, email status and errors. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_retry_emails` | ✎ | send again the co-author emails that failed (of a submission or of the journal). |
| [controlledVocabSplitter](https://github.com/OJSBR/controlledVocabSplitter) | `split_keywords` | ✎ | split keywords, subjects, disciplines and agencies typed as one line ("a; b; c") into separate terms in a version of a submission, with the journal's separators. The preview shows before and after. |
| [crossrefConference](https://github.com/OJSBR/crossrefConference) | `conference_issue_event` | ✎ | read or set the event data of an issue deposited as proceedings (conferenceAcronym, conferenceNumber, conferenceTheme, and when the TIB conference plugin is off: conferenceDateBegin, conferenceDateEnd, conferencePlaceStreet, conferencePlaceCity, conferencePlaceCountry, conferenceOnline). |
| [crossrefGalleyDoi](https://github.com/OJSBR/crossrefGalleyDoi) | `galley_doi_check` |  | for each galley of a submission, its DOI and whether it will be deposited as a component (or why not: no DOI, no title). |
| [customMetadata](https://github.com/OJSBR/customMetadata) | `custom_metadata_get` |  | the extra metadata fields of the journal (key, label, type, multilingual, editors only) and, with submissionId, their values on a version. |
| [customMetadata](https://github.com/OJSBR/customMetadata) | `custom_metadata_set` | ✎ | set extra metadata fields on a version of the article (values: key => text, or key => {locale: text} for multilingual fields). |
| [mostRead](https://github.com/OJSBR/mostRead) | `most_read_articles` |  | the most read articles of the journal in the block's period (file downloads), as the sidebar block lists them. "refresh" clears the block's cache first. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_list` |  | newsletters of the journal (draft, sending, done, cancelled) and their sends with counters (sent, failed, pending, unsubscribed). |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_get` |  | a newsletter with its audience, filters, contents per language and sends. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_save_draft` | ✎ | create or change a draft: internal title, audience (role ids, or allEligible), filters, and contents per locale (subject, html, text, senderName, replyTo). |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_recipients` |  | how many people a newsletter would reach now (unsubscribed and suppressed addresses left out), with a sample. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_send` | ✎⚠ | start sending a draft to its audience (first batch now, the rest by the plugin's queue). Cannot be undone. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_cancel` | ✎⚠ | cancel a draft or a send in progress. |
| [ojsbrJatsViewer](https://github.com/OJSBR/ojsbrJatsViewer) | `jats_galley` | ✎ | check an XML galley (valid JATS for the viewer, main language and translations found); clearCache=true makes the viewer render it again. |
| [ojsbrReviewerMagicLink](https://github.com/OJSBR/ojsbrReviewerMagicLink) | `reviewer_link_audit` |  | recent one-click reviewer logins (reviewer, review assignment, date, IP, browser) and mail-scanner requests ignored; with reviewAssignmentId, that link's validity and uses. |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_articles` |  | search the published articles of the journal (titles, abstracts, authors, keywords, subjects), ranked by relevance, accent-insensitive, with AND/OR/NOT and "phrases". |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_index_status` |  | whether the index is ready or being built, how many published articles it holds against the journal's total, articles missing from it, and the last 24 hours (searches, cache hits, slow, refused, failed). |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_index_rebuild` | ✎ | rebuild the index of the journal (scheduled and run by the plugin's task), or index one article now (submissionId), or clear the result cache (clearCache). |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_orders_list` |  | the OJSBR service orders (JATS XML markup) of the journal's submissions as last recorded: order number, production and payment situation, missing credit, upload errors, galleys applied; and whether the connector is configured. |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_order_get` |  | ask the OJSBR connector for an order (signed answer) and update what is recorded for its submissions. |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_order_create` | ✎⚠ | create an OJSBR service order (JATS XML markup) for submissions, sending their files, as the plugin's page does. The order may be billed. |
| [ojsbrSitemap](https://github.com/OJSBR/ojsbrSitemap) | `sitemap` | ✎ | whether the sitemap of each language is up to date and how many addresses it lists; regenerate=true rebuilds it now. |
| [ojsbrSubmissionDate](https://github.com/OJSBR/ojsbrSubmissionDate) | `set_submission_date` | ✎ | correct the date a submission was submitted (YYYY-MM-DD; the time is kept, future dates are refused; the change is logged). |
| [ojsbrSubmissionQueueReport](https://github.com/OJSBR/ojsbrSubmissionQueueReport) | `queue_report_summary` |  | the totals of every dashboard list and of each main situation (which add up to the total), for the filters given. |
| [ojsbrSubmissionQueueReport](https://github.com/OJSBR/ojsbrSubmissionQueueReport) | `queue_report_rows` |  | a page (30) of the report table: main situation, lists, stage, editors, current round with reviewers and deadlines, last decision, days without activity. |
| [orcidManualEntry](https://github.com/OJSBR/orcidManualEntry) | `set_contributor_orcid` | ✎ | set the ORCID iD of a contributor (checked with the ORCID checksum and saved as https://orcid.org/...). Not an authenticated ORCID. |
| [pln](https://github.com/OJSBR/pln) | `preservation_status` |  | whether the journal can preserve its content in the PKP Preservation Network (terms agreed, network accepting, ISSN) and its deposits with state, dates and errors. |
| [pln](https://github.com/OJSBR/pln) | `preservation_reset_deposit` | ✎ | queue a deposit to be packaged and sent again (as the reset button of the status page). |
| [recommendByAuthor](https://github.com/OJSBR/recommendByAuthor) | `articles_by_same_author` |  | other published articles of the journal by the authors of an article (matched by normalised name or ORCID), as listed on the article page. |
| [recommendBySimilarity](https://github.com/OJSBR/recommendBySimilarity) | `similar_articles` |  | published articles of the journal similar to an article (any submission, also one in review: live=true), with the terms used, as the plugin computes them. |
| [reviewerDirectory](https://github.com/OJSBR/reviewerDirectory) | `reviewer_directory_search` |  | reviewers of the journal with situation (overdue, busy, reviewing, recent, idle, new), active and completed reviews, acceptance and on-time rates, average days, rating, interests, ORCID, country. Filters and sorting as on the directory page; 30 per page. |
| [reviewerDirectory](https://github.com/OJSBR/reviewerDirectory) | `reviewer_roster` |  | the reviewers who completed reviews in a period or for an issue (the reviewer roster journals publish to thank them), with how many reviews each. |
| [reviewerLattes](https://github.com/OJSBR/reviewerLattes) | `reviewers_lattes` |  | reviewers of the journal with their Lattes CV link, or only those without one (missingOnly). |
| [reviewerLattes](https://github.com/OJSBR/reviewerLattes) | `set_reviewer_lattes` | ✎ | save the Lattes CV of a user (16-digit Lattes ID, K-ID or URL), validated and normalised as the plugin does. |
| [reviewerRecommendationManager](https://github.com/OJSBR/reviewerRecommendationManager) | `reviewer_recommendation_options` |  | the recommendations reviewers of this journal can choose, with the journal's labels, order, which are off, and how many reviews used each. |
| [shariff](https://github.com/OJSBR/shariff) | `share_buttons` | ✎ | read or change the share buttons of the journal: shariffServicesSelected: List of services: twitter, facebook, linkedin, mail, whatsapp, telegram... shariffThemeSelected: standard, grey or white. shariffPositionSelected: submission, footer or sidebar. shariffOrientationSelected: horizontal or vertical. shariffEnableWCAG: Accessible markup (true/false). shariffShowBlockHeading: Heading in the block (true/false). shariffPublicationSharingLink: publicationUrl or doiUrl. |
| [staticEditorialTeam](https://github.com/OJSBR/staticEditorialTeam) | `editorial_team_text` | ✎ | read or replace the static editorial team text of the journal (HTML per locale), shown on the masthead page by the plugin. |
| [viewcounter](https://github.com/OJSBR/viewcounter) | `article_view_counts` |  | abstract views and galley downloads of published articles, the numbers the plugin shows to readers. |
| [visitorMap](https://github.com/OJSBR/visitorMap) | `visitors_by_country` |  | accesses to the journal per country in a period, total or unique, with the plugin's scraper filter applied unless clean=false. |
| [visitorMap](https://github.com/OJSBR/visitorMap) | `visitor_map_aggregate` | ✎ | run the aggregation of the access statistics now (it also runs every hour). |

</details>

> The core `check_submission_requirements` tool also executes rules from **requiredAuthorMetadata** and **requiredMultilingualMetadata**. OMP-only plugins (`assignEditorGeneral`, `audioPlayer`, `pdfFlipbook`, `volumeEditorField`, OMP `crossref`) and `ojsbrWebhook` (OJS 3.4 only) have no bridge.

---

## Verified Clients & Acceptance Criteria

| Client | Mode | Result |
| :--- | :--- | :--- |
| **Claude Code 2.1.330** | `claude mcp add --transport http … --header "Authorization: Bearer …"`, `claude mcp list` | ✔ Connected (authenticated, `initialize`) |
| **Official MCP TypeScript SDK 1.32.2** (`StreamableHTTPClientTransport`) | Bearer header, SSE responses | ✔ `initialize`, `tools/list` (filtered by credential), `tools/call`, `notifications/progress` via `onprogress`, refused call returned as `isError` |
| **`curl` / Python** (`tools/dev/mcp.py`) | Bearer and `X-MCP-Token` | ✔ All tools, full editorial workflow, and acceptance criteria |

Codex, Cursor, VS Code, Gemini CLI, and custom connectors in Claude's apps use the same Streamable HTTP transport with Bearer auth; their setup is listed above but was not run against this release.

<details>
<summary>Acceptance Criteria (Verified on OJS 3.5.0.6)</summary>

| # | Criterion | How It Was Verified |
| :---: | :--- | :--- |
| 1 | Installs and activates on a clean OJS 3.5 | Clean OJS 3.5.0.6 (Docker), package from `git archive`, installed and enabled in two journals; tables created; management page opens |
| 2 | Two credentials of the same account with different journals/tools yield different access; revoking one preserves the other | `tools/dev/acceptance_test.py` 2a–2f (plus browser-based revocation) |
| 3 | Credential for journal A cannot list journal B or open a journal B submission by ID | 3a–3e (also tested through journal B's endpoint and with an A+B credential specifying A) |
| 4 | Credential cannot open inaccessible submissions; removing access blocks the next call immediately | 4a–4i: section editor sees only assigned submissions (counts computed before pagination); removing assignment, losing role, and disabling account apply on the next call with the same token |
| 5 | Successes, refusals, and failures are audited; tokens never appear | 5a–5c and audit table inspection (zero `ojsmcp_` values in any entry) |
| 6 | A real MCP client authenticates, discovers, and executes tools | Claude Code (connected) and official TypeScript SDK (discover + execute); reproducible snippets above |

Manager tools (invite to roles, add/remove roles, disable/edit accounts, journal settings & sections, payment settings, publication fees, DOI assignment/deposit/states) and SSE progress run in `tools/dev/manager_test.py`. The complete editorial workflow (assign editor → send to review → invite reviewer → change dates → remind → discuss with author → edit metadata → confirm review & thank → accept → production → issue → galley → schedule → publish issue → new version) runs end-to-end in `tools/dev/workflow_test.py`, verifying OJS's own emails and populated template variables in the email log.

</details>

---

## Development, Testing & CI

Spin up a clean local OJS 3.5.0.6 + MariaDB environment with the plugin mounted and run the test suites:

```bash
docker compose -f tools/dev/docker-compose.yml -p mcpojs up -d   # clean OJS 3.5.0.6 + MariaDB
tools/dev/install.sh                                                    # web installer (admin / admin123)
tools/dev/ojs.sh php lib/pkp/tools/installPluginVersion.php plugins/generic/mcpOjs/version.xml
tools/dev/ojs.sh php plugins/generic/mcpOjs/tools/dev/seed.php   # journals A & B, users, submissions (Password1234!)

# End-to-end editorial workflow & acceptance criteria
read ID TOKEN <<< "$(tools/dev/ojs.sh php plugins/generic/mcpOjs/tools/dev/admin.php credential manager Codex journala,journalb all)"
python3 tools/dev/workflow_test.py "$TOKEN" 2
python3 tools/dev/acceptance_test.py

# People, settings, payments, DOIs, and SSE progress
read ID TOKEN2 <<< "$(tools/dev/ojs.sh php plugins/generic/mcpOjs/tools/dev/admin.php credential manager Manager journala all noconfirm)"
python3 tools/dev/manager_test.py "$TOKEN2" 2

# Login As workflow: author create → review → revision → discussion
read ID TOKEN3 <<< "$(tools/dev/ojs.sh php plugins/generic/mcpOjs/tools/dev/admin.php credential manager Impersonator journala all noconfirm impersonate)"
python3 tools/dev/impersonation_workflow_test.py "$TOKEN3"
```

- **PHPUnit tests** live in `tests/` (class loading against `pkp-lib`, locales, tokens, audit sanitising, tool schemas, token extraction) and run inside the dev container using [`tools/dev/phpunit-bootstrap.php`](tools/dev/phpunit-bootstrap.php). Both `tools/` and `tests/` are excluded from release packages.
- **CI pipeline:** On every push, `pkp/pkp-github-actions` builds OJS `stable-3_5_0` with the PKP test dataset across **PHP 8.2 & 8.3** and **MySQL & PostgreSQL**, then runs [`.github/actions/tests.sh`](.github/actions/tests.sh):
  1. [`tests/ci/setup.php`](tests/ci/setup.php) `install` — registers the plugin, creates tables, adds a second journal (no assigned roles), and enables the plugin in all journals.
  2. PHPUnit test suite.
  3. [`tests/ci/mcp_test.py`](tests/ci/mcp_test.py) over HTTP — authentication (missing/unknown token, `X-MCP-Token`), `initialize`/notifications/`ping`, filtered `tools/list`, read tools, authorization boundaries, preview + `confirm=true` writes, SSE progress, dynamic role revocation/restoration, Login As edge cases (numeric usernames, expiry, disabled targets, batches, roleless targets), revocation, and audit log hygiene. Run locally with:
     ```bash
     OJS_BASE=http://localhost:8090/index.php OJS_PHP="docker exec -w /var/www/html mcpojs-ojs-1 php" python3 tests/ci/mcp_test.py
     ```
  4. [`tools/dev/impersonation_workflow_test.py`](tools/dev/impersonation_workflow_test.py) against the seeded journals from `tools/dev/seed.php`.
  5. [`tests/ci/tasks_test.py`](tests/ci/tasks_test.py) verifying `get_my_tasks` for manager, editor, reviewer, and author across every submission stage.

---

## Limitations

- **Static Bearer token auth:** OAuth 2.1 is not yet implemented. Clients must be able to send a fixed token in a header, as Claude's apps, Claude Code, Codex, Cursor, VS Code and Gemini CLI do. People who share a connector share its OJS account.
- **`publish_issue` scope:** Does not send the "new issue" reader notification or run the public-identifier assignment form for non-DOI pubId plugins (DOIs are assigned as in the issue grid).
- **Queued DOI deposits:** Deposits execute through OJS's job runner (`list_dois` reports progress/outcome). Registration agency credentials must still be configured in the agency plugin.
- **Payments scope:** Covers fees, settings, completed payments, and publication fee status. Subscriptions (types, individual, and institutional) are not yet supported.
- **People management:** Invitations follow the OJS 3.5 email acceptance flow; passwords can never be set by agents, and user edits require `Validation::canAdminister()`.
- **Protocol scope:** No resource subscriptions, no argument completion, and no server-initiated (`GET`) event stream.
- **File handling:** Transfers use base64 within the configured size limit. PDF and Word text extraction depends on OJS `[search]` helper binaries (see [Quick Start](#quick-start)).
- **Language:** The management UI, documentation, and tool descriptions sent to agents are English-only.

## Roadmap

1. **OAuth 2.1** authorization (MCP authorization spec) so that each person signs in with their own OJS account instead of sharing a token, and for clients that only take OAuth, with per-journal and per-tool consent.
2. Rule-based editor assignment suggestions (section, keywords, workload) and similarity-based reviewer suggestions.
3. Reader notifications and pubId assignment on issue publication; issue and galley DOIs; subscriptions.
4. IP allow-lists, per-credential rate limits, CSV audit log export, and retention policies.
5. Publication in the PKP Plugin Gallery.

> Publishing, declining, and emailing are already implemented and pass through preview/confirmation unless explicitly disabled on a credential.

---

## Credits, Contributing & License

- **Upstream & Copyright:** Built on the original plugin by [OJSBR](https://github.com/OJSBR/lorenzoOjsMcp) — Copyright (c) 2026 [OJSBR](https://ojsbr.com).
- **Platform:** Built on the work of the [Public Knowledge Project](https://pkp.sfu.ca), reusing OJS 3.5 repositories, forms, decision types, and authorization policies.
- **Protocol:** [Model Context Protocol](https://modelcontextprotocol.io) by Anthropic and the MCP community.
- **Community:** See [`CONTRIBUTING.md`](CONTRIBUTING.md) and [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md) before opening a pull request.
- **License:** Distributed under the GNU GPL v3 — see [`LICENSE`](LICENSE).
