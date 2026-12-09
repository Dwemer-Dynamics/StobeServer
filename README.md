<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/readme/stobe-title-dark.png">
    <img src="assets/readme/stobe-title-light.png" alt="STOBE" height="96">
  </picture>
</p>

<p align="center"><b>AI Framework for Kenshi.</b><br>Server and dashboard</p>

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/STOBE"><img src="https://img.shields.io/badge/Kenshi%20mod-STOBE-555?style=for-the-badge" alt="Stobe Kenshi mod"></a>
  <a href="https://dwemerdynamics.com/stobe/installation.html"><img src="https://img.shields.io/badge/Install%20guide-dwemerdynamics.com-555?style=for-the-badge" alt="Install guide"></a>
  <a href="https://discord.gg/NDn9qud2ug"><img src="https://img.shields.io/badge/Discord-Join-5865F2?style=for-the-badge&logo=discord&logoColor=white" alt="Discord"></a>
  <a href="https://www.patreon.com/DwemerDynamics"><img src="https://img.shields.io/badge/Patreon-Support-F96854?style=for-the-badge&logo=patreon&logoColor=white" alt="Patreon"></a>
</p>

StobeServer is the brain behind the [Stobe Kenshi mod](https://github.com/Dwemer-Dynamics/STOBE). You do not install it by hand. DwemerDistro installs, updates and runs it for you.

<p align="center">
  <a href="https://github.com/Dwemer-Dynamics/DwemerDistro-Launcher/releases/latest"><img src="assets/readme/download-dwemerdistro.png" alt="Download DwemerDistro" width="440"></a>
</p>

## What the server does

DwemerDistro turns your PC into a full AI stack for Kenshi. StobeServer is the core of it: everything Stobe's NPCs say, remember and do runs through here.

- **Runs every conversation.** Builds each NPC's prompt from their memories, faction, location and the world around them, then streams the reply back to the game.
- **Long-term memory.** A PostgreSQL database with vector search keeps NPC memories, relationships and event history. A background processor summarises them without slowing down chat.
- **Voices and speech.** Connects to cloud or local text-to-speech, including voice cloning, and to speech recognition so you can talk out loud.
- **Any AI you like.** OpenRouter, Groq, Google and other cloud services, or local models through DwemerDistro's LLM Studio and KoboldCpp.
- **One dashboard for everything.** Quickstart, AI services, NPC biographies, voices, prompts, actions, world knowledge, relationships and logs, all in your browser.
- **Playthrough saves.** Save, switch, export and restore Stobe data for each playthrough.
- **Built to extend.** Server plugins and an addon API let modders add new behaviour.

## Get started

1. **Install [DwemerDistro](https://github.com/Dwemer-Dynamics/DwemerDistro-Launcher/releases/latest).** Follow the [install guide](https://dwemerdynamics.com/stobe/installation.html).
2. **Start the server.** Click **Start Server** in DwemerDistro. The dashboard opens in your browser.
3. **Set up your AI.** In **Quickstart**, paste an [OpenRouter](https://openrouter.ai/) key, pick a voice and click **Save**.
4. **Install the mod.** Get [Stobe](https://github.com/Dwemer-Dynamics/STOBE) and follow its setup steps.

## Help

- [FAQ](https://dwemerdynamics.com/stobe/faq.html)
- [Configuration](https://dwemerdynamics.com/stobe/configuration.html), [AI models](https://dwemerdynamics.com/stobe/llm.html) and [text-to-speech](https://dwemerdynamics.com/stobe/tts.html)
- [Log files and debugging](https://dwemerdynamics.com/stobe/log-files-and-debugging.html)
- [Remote hosting](https://dwemerdynamics.com/stobe/remote-hosting-guide.html)
- Still stuck? Ask in [Discord](https://discord.gg/NDn9qud2ug).

<details>
<summary><b>For developers</b></summary>

For AI assistants and coding agents, start with [AGENTS.md](AGENTS.md), then the [architecture and custom-extension guide](docs/agent-guide.md) and [setup and validation guide](docs/building.md). These files ship with the server; preserve their relative paths in application packages.

PHP backend server for the Stobe AI Framework for Kenshi.
It is the Kenshi-side counterpart to HerikaServer patterns (event routing, prompt building, connector model), with Stobe-specific schema and game logic.

### Runtime Topology

1. Kenshi + `Stobe.dll` sends HTTP events to StobeServer.
2. StobeServer routes events through `main.php` and `processor/*`.
3. Prompt/context is built from DB state and recent event history.
4. LLM connectors generate responses.
5. Responses are streamed back to the plugin and optional TTS is produced/cached.

### Background Processor

StobeServer now includes a Herika-style background processor:

- `service/start.sh`: daemon loop with heartbeat listener (`127.0.0.1:12346`).
- `service/manager.php`: periodic cycle tick for non-interactive workloads.
- UI auto-start/status hooks in `ui/index.php` and `ui/home.php`.

The processor is intended for periodic maintenance workloads that should not
add latency to foreground chat responses:

- Middle-term memory summarization (`stobeMaybeRunMiddleTermCycle`).
- Regular memory packing/summarization (`stobeMaybeRunRegularMemoryCycle`).
- Dynamic profile refresh (`stobeMaybeRunDynamicProfileCycle`).

### Key Paths

- `main.php`, `stream.php`, `chat.php`, `gamedata.php`, `stt.php`: main HTTP entry points.
- `lib/bootstrap.php`: canonical runtime bootstrap and shared includes.
- `lib/settings.php`: `general_settings` read/write helpers.
- `lib/chat_helper_functions.php`: prompt assembly, world knowledge retrieval, response shaping.
- `processor/`: event processors (`chat.php`, `rechat.php`, `bored.php`, `combat.php`, `context.php`, `location.php`, etc).
- `connector/`: LLM connectors.
- `tts/`, `stt/`: speech connectors.
- `ui/`: dashboard and admin pages.
- `data/schema.sql`: schema + default settings.
- `log/`: runtime logs.
- `soundcache/`: TTS audio cache.

### Settings Model

StobeServer is DB-config driven:

- Runtime settings are stored in `general_settings`.
- There is no runtime `conf.php`/INI settings model for server behavior.
- Global Settings UI reads/writes those DB keys.

### Requirements

- PHP 8.2+ with Apache
- PostgreSQL with pgvector
- DwemerDistro/WSL runtime (recommended deployment target)

### Database Setup

Create or update a local WSL database with:

```powershell
powershell -ExecutionPolicy Bypass -File .\tools\create-stobe-db-wsl.ps1
```

StobeServer requires a UTF-8 PostgreSQL database because NPC profiles, event
history, prompts, memories, and structured JSON can contain Unicode. Older
builds could inherit `SQL_ASCII` from the PostgreSQL template. Normal
DwemerDistro updates now detect and migrate those databases before applying
schema updates. The server returns a database-upgrade maintenance response
instead of continuing against an incompatible or incomplete schema.

To run or retry the complete repair manually:

```bash
sudo php /var/www/html/StobeServer/debug/run_db_updates.php
```

The updater invokes the UTF-8 migration when required, creates a safety dump
and a disconnected rollback database, restores all Stobe application schemas
into UTF-8, verifies every table row count and sequence position, and then
replays pending database updates.

### Biography voice filters

Biography imports and exports accept an optional `tts_filter_preset` column. Choose a trusted preset from the biography editor's Voice Filter list; custom audio filter expressions are not accepted. The preset seeds newly created NPCs only and does not overwrite existing NPC choices. Use `none` to disable filtering explicitly. Older imports without the column preserve saved presets.
Stobe uses presets from selected biography traits: unique traits take priority over random traits, then personality, backstory, speechstyle, occupation, appearance, and goals. Blank means no new preset; `none` explicitly prevents a lower-priority trait from supplying one.

### PR Submissions

Building AI systems is complex, and changes can unintentionally affect other connected systems. Before opening a pull request, follow the repository PR template and make sure the change has been discussed with either `RANGROO` or `tyler.maister` in Discord. When adding new features, prefer making them optional or toggleable where practical.

</details>

## License

See [LICENSE](LICENSE).

<p align="center"><a href="https://dwemerdynamics.com"><sub>A Dwemer Dynamics project</sub></a></p>
