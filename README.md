<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/readme/dialectic-title-dark.png">
    <img src="assets/readme/dialectic-title-light.png" alt="DIALECTIC" height="96">
  </picture>
</p>

<p align="center"><b>AI Framework for Fallout: New Vegas and Tale of Two Wastelands.</b><br>Server and dashboard</p>

## Looking for Dialectic?

**Go to the [Dialectic repository](https://github.com/Dwemer-Dynamics/Dialectic).** It has the mod download and the full setup steps.

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/Dialectic"><img src="https://img.shields.io/badge/Get%20Dialectic-Fallout%3A%20New%20Vegas%20mod-d98f40?style=for-the-badge" alt="Get Dialectic"></a>
</p>

You don't need to download this repository. DwemerDistro installs, updates and runs DialecticServer for you.

## Help

- [Install guide](https://dwemerdynamics.com/dialectic/installation/) and [FAQ](https://dwemerdynamics.com/dialectic/faq/)
- Ask in [Discord](https://discord.gg/NDn9qud2ug)

<details>
<summary><b>For developers</b></summary>

For AI assistants and coding agents, start with [AGENTS.md](AGENTS.md),
[the runtime and custom-plugin guide](docs/agent-guide.md), and
[development setup](docs/building.md). Keep these files with installed servers.

DialecticServer is the Fallout: New Vegas backend for Dialectic.

This server owns the Fallout: New Vegas runtime, UI, database schema, prompts, and connector configuration used by the Dialectic xNVSE plugin.

### Current State

- `main.php` is the JSON endpoint used by the FNV/xNVSE plugin.
- Runtime game events are stored in Dialectic's `eventlog` and related Fallout-specific context tables.
- `main_dialectic_pipeline.php` runs the active dialogue, rechat, actions, memories, STT, and TTS flow.
- DialecticServer owns its config, UI, connectors, profiles, eventlog, processors, services, and database updates.
- Vision connector support is currently disabled.
- The dev server uses port `8085`.

### Run Locally

From this directory:

```powershell
powershell -ExecutionPolicy Bypass -File .\start-dev.ps1
```

Client config should point at:

```text
Host=127.0.0.1
Port=8085
DialecticServer/main.php
```

The UI is available at:

```text
http://127.0.0.1:8085/DialecticServer/ui/index.php
```

### Quickstart

After DialecticServer and its database are running, open:

```text
http://127.0.0.1:8085/DialecticServer/ui/quickstart.php
```

The Quickstart Setup page follows the HerikaServer onboarding flow and configures
the settings needed for a first in-game response:

1. Enter an OpenRouter API key, or enable the local Player2 connector.
2. Select the initial TTS connector.
3. Select Parakeet or Deepgram for microphone STT.
4. Enter a Deepgram key when Deepgram is selected.
5. Review the Standard, Fast, Powerful, and Experimental LLM presets.
6. Click **Save and Continue**. The page validates every save step before opening the home page.

The player name is detected from Fallout: New Vegas and is not entered manually.
Advanced connector configuration remains available from the Configuration Hub.

### Database

DialecticServer uses its own PostgreSQL database named `dialectic` on the local WSL PostgreSQL service.

Default connection settings:

```text
host=127.0.0.1
dbname=dialectic
user=dwemer
password=dwemer
```

Create or update the database with:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\create-dialectic-db-wsl.ps1
```

Reset and rebuild the database from the Dialectic baseline plus update chain with:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\create-dialectic-db-wsl.ps1 -Reset
```

The script imports `data/database_default.sql` when the baseline schema is missing, then runs `tools/bootstrap-database.php`, which applies `debug/db_updates.php`.

Dialectic requires a UTF-8 PostgreSQL database because NPC `metadata` and
`extended_data` are stored as `jsonb`. Older test builds could inherit
`SQL_ASCII` from the PostgreSQL template. Migrate an affected WSL installation
without discarding its data by running:

```bash
sudo bash /var/www/html/DialecticServer/tools/migrate-dialectic-db-utf8-wsl.sh
```

The migration creates a safety dump and a disconnected rollback database,
restores into a UTF-8 database, and compares every application table row count
before replacing the active database.

### Release Audit

Validate the tracked server tree before publishing a release:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\audit-release-tree.ps1
```

The audit lints tracked PHP, validates JSON, checks required entry points, verifies
that every selectable TTS/STT driver has an implementation, and rejects generated
runtime files or vendored test dependencies in Git.

Unit-test dependencies are intentionally not committed. Install and run them with:

```bash
cd unittests
composer install
./vendor/bin/phpunit
```

### Development Flow

Changes move through `feature/* -> unstable -> dev -> dialectic`. Open normal
pull requests against `unstable`; promotion pull requests move tested changes
from `unstable` to `dev`, then from `dev` to the default release branch
`dialectic`. See [CONTRIBUTING.md](CONTRIBUTING.md) for the full policy.

### Planning Docs

- [JSON data transfer audit](docs/json-data-transfer-audit.md)

### Biography voice filters

Biography imports and exports accept an optional `tts_filter_preset` column. Choose a trusted preset from the biography editor's Voice Filter list; custom audio filter expressions are not accepted. The preset seeds newly created NPCs only and does not overwrite existing NPC choices. Use `none` to disable filtering explicitly. Older imports without the column preserve saved presets.
Append the column after refid (column 16) in biography CSV files. An explicitly blank value is treated as none.

</details>

## License

See [LICENSE](LICENSE).

<p align="center"><a href="https://dwemerdynamics.com"><sub>A Dwemer Dynamics project</sub></a></p>
