# Zebra - Time Tracking CLI Tool

A powerful command-line time tracking application built with PHP 8.4.

Zebra helps you track time spent on activities, which belong to projects. It supports both local and remote (Zebra API) project management.

## About

This library is based on [Watson](https://github.com/jazzband/Watson), a wonderful Python-based CLI time tracking tool.
Zebra is a PHP port/reimplementation that adds Zebra-specific features.
Pull requests are welcome!

**Note**: Zebra is intended for use by employees of Liip, who have access to Zebra, Liip's proprietary management system.

## Features

- **Time Tracking**: Start, stop, and manage time tracking sessions (frames)
- **Project Management**: Support for both local and Zebra API projects
- **Activity Tracking**: Track time against activities (activities belong to projects)
- **Task Management**: Keep a to-do list with due dates and issue tags
- **Timesheet Management**: Create, edit, list, sync, and manage timesheet entries
- **Reporting**: Generate reports and aggregate time spent by project and day
- **Frame Management**: Add, edit, remove, and view time tracking frames
- **Backup & Restore**: Automatic daily backups and manual backup/restore functionality
- **User Management**: Initialize and manage user information and roles
- **Configuration**: Manage application settings via CLI or config file
- **Autocompletion**: Shell autocompletion support for commands
- **Standalone Executables**: Runs without PHP on Linux, macOS and Windows; also available as PHAR

## Requirements

- Zebra API token (for synchronization with the Zebra API)
- PHP 8.4 or higher, except for the [standalone executables](#standalone-executable-no-php-needed)
- Composer, only to run or build Zebra from source

The development dependencies also require the PCOV extension (see [Testing](#testing)). Without it, add `--ignore-platform-req=ext-pcov` to the Composer commands below.

## Installation

### Standalone Executable (no PHP needed)

Every [release](https://github.com/tcrawf/zebra/releases/latest) contains these files:

| File | For |
|---|---|
| `zebra-linux-x86_64` | Linux, Intel/AMD |
| `zebra-macos-aarch64` | macOS 12 or newer, Apple Silicon |
| `zebra-windows-x86_64.exe` | Windows, Intel/AMD |
| `zebra.phar` | Every system with PHP 8.4 or higher |

All of them contain the same Zebra and use the same data and configuration.

The files are command line programs: start them in a terminal, not with a double click.

On Linux (on macOS, use `zebra-macos-aarch64`):

```bash
curl -fLO https://github.com/tcrawf/zebra/releases/latest/download/zebra-linux-x86_64
chmod +x zebra-linux-x86_64
./zebra-linux-x86_64 install
```

On Windows, in PowerShell:

```powershell
curl.exe -fLO https://github.com/tcrawf/zebra/releases/latest/download/zebra-windows-x86_64.exe
.\zebra-windows-x86_64.exe install
```

With PHP, on every system:

```bash
curl -fLO https://github.com/tcrawf/zebra/releases/latest/download/zebra.phar
php zebra.phar install
```

`install` copies the file to `~/.local/bin/zebra` (on Windows: `bin\zebra.exe` in your user directory), offers to add this directory to your PATH, sets up the autocompletion of Bash or Zsh and offers to set up the connection to Zebra. Afterwards, you can delete the downloaded file.

The executables are not signed. If you download them with a browser, the system may block them:

- macOS: run `xattr -d com.apple.quarantine zebra-macos-aarch64` first.
- Windows: start the file in a terminal. If "Windows protected your PC" appears, choose "More info" and "Run anyway".

### Via Composer (Packagist)

```bash
composer create-project tcrawf/zebra
cd zebra
```

Or specify a specific version:

```bash
composer create-project tcrawf/zebra:2.0.1
```

### From Source

1. Clone the repository:

```bash
git clone <repository-url>
cd zebra
```

2. Install dependencies:

```bash
composer install
```

### Install from Source

Install your source to your system (optional, but highly recommended):

```bash
./bin/zebra install
```

This will build the PHAR (if needed) and install the `zebra` executable to:

- `~/.local/bin/zebra` on Unix/Linux/macOS
- `~/bin/zebra` on Windows

The installation offers to add this directory to your PATH. Open a new terminal afterwards.

### Updating

Update an installed PHAR or standalone executable to the latest [release](https://github.com/tcrawf/zebra/releases):

```bash
zebra self-update          # download and install the latest release
zebra self-update --check  # only check whether there is a newer one
```

The download is compared with the checksum that GitHub publishes for it and started once before it replaces the installed file. If anything fails, the installed version stays in place.

`self-update` was added in version 2.0.0. To update an older installation, or to install unreleased changes, update the source and run `./bin/zebra install` again.

### Configuration

Zebra uses three environment variables:

1. **ZEBRA_TOKEN**: Your Zebra API authentication token
2. **ZEBRA_BASE_URI**: The base URI for the Zebra API (e.g., `https://api.example.com`). It must use `https`, except for `localhost`, `127.0.0.1` and `[::1]`.
3. **TZ**: Your timezone identifier (e.g., `Europe/Zurich`, `America/New_York`). Defaults to `Europe/Zurich` with a warning.

The easiest way is to let Zebra ask for them:

```bash
zebra setup
```

It tests the connection and saves the values in the `.env` file (see below), readable for you only. Run it again to change them, e.g. if your token has expired.

You can also set them yourself in one of two ways:

#### Option 1: Environment Variables

They override the `.env` file, and every program that you start from the shell can read them. Add these lines to your shell profile:

```bash
export ZEBRA_TOKEN=your_token_here
export ZEBRA_BASE_URI=https://api.example.com
export TZ=Europe/Zurich
```

#### Option 2: .env File

Create a `.env` file:

```env
ZEBRA_TOKEN=your_token_here
ZEBRA_BASE_URI=https://api.example.com
TZ=Europe/Zurich
```

Where Zebra looks for the file depends on how you run it:

- `bin/zebra`: in the project root
- Installed PHAR or standalone executable: `~/.config/zebra/.env`

Environment variables take precedence over `.env` file values. Zebra reads only its own settings from the file and ignores all others.

The PHAR and the standalone executables do not read a `.env` file from the current directory, because a file in a directory you do not trust could redirect API requests, including your token, to another server. The file contains your token, so make it readable for you only: `chmod 600 ~/.config/zebra/.env`.

For a list of valid timezone identifiers, see: https://en.wikipedia.org/wiki/List_of_tz_database_time_zones

## Usage

Zebra provides a command-line interface for tracking time. Activities belong to projects, and you track time against activities.

### Quick Start

```bash
# First-time setup: set the connection, choose your user and default role, then load projects and activities
zebra setup
zebra user --init
zebra refresh

# Track time
zebra start my_activity +"ABC-123: Fix the login form"
zebra status
zebra stop

# Review the day, turn it into timesheets and send them to Zebra
zebra log --day
zebra timesheet:from-frames --dry-run
zebra timesheet:from-frames
zebra timesheet:push
```

### Available Commands

#### Time Tracking

- **start** - Start tracking time for an activity (`--stop` stops the running one at the same time)
- **stop** - Stop the currently running time tracking session
- **status** - Display the current tracking status
- **cancel** - Cancel the last start command (time will not be recorded)
- **restart** - Restart tracking time for a previously stopped activity (`--stop` as for `start`)
- **add** - Add time to an activity that was not tracked live (`--force` allows overlapping times)

The description follows the activity and starts with a `+`: `zebra start my_activity +Fix the login`. Without an activity, Zebra uses the last one with the same issue keys: `zebra start "+ABC-123 more work"`.

#### Frame Management

- **frames** - Display all frame IDs
- **edit** - Edit an existing frame (`--force` allows overlapping times)
- **remove** - Remove a frame (scripts need `--force`, because there is no confirmation)

#### Project & Activity Management

- **projects** - Display all available projects or add/edit a local project
- **activities** - Display all available activities or add/edit a local activity
- **delete-project** - Delete a local project
- **delete-activity** - Delete a local activity

#### Task Management

- **task:create** - Create a new task
- **task:list** - List tasks (completed tasks are hidden by default; `--due-before` with a date includes that day)
- **task:edit** - Edit an existing task
- **task:complete** - Mark a task as completed
- **task:delete** - Delete a task

#### Timesheet Management

- **timesheet:create** - Create a new timesheet entry
- **timesheet:from-frames** - Create timesheet entries from frames
- **timesheet:edit** - Edit an existing timesheet entry
- **timesheet:list** - List timesheet entries
- **timesheet:push** - Push local timesheets to Zebra API
- **timesheet:pull** - Pull timesheets from Zebra API
- **timesheet:delete** - Delete a timesheet entry
- **timesheet:merge** - Merge multiple timesheet entries of the same day

Hours are written as `1.5` or `1,5`, in steps of 0.25. `timesheet:edit`, `timesheet:delete`, `timesheet:push` and
`timesheet:pull` accept a UUID, its first characters (at least four), or a position (`1` is the latest timesheet).

`timesheet:from-frames` creates one timesheet for each combination of activity, issue keys and role.

If a timesheet was changed both locally and in Zebra, `timesheet:push` and `timesheet:pull` report a conflict, keep both
versions and exit with an error. Choose the version to use:

```bash
zebra timesheet:pull <uuid> --force              # replace the local version with the one of Zebra
zebra timesheet:push <uuid> --force --overwrite  # replace the version in Zebra with the local one
```

`--force` alone skips the questions. `timesheet:push --force` does not overwrite changes that were made in Zebra, but
`timesheet:pull --force` replaces local changes that were not pushed yet.

#### Reporting

- **report** - Display a report of time spent on each project
- **aggregate** - Display a report aggregated by day
- **log** - Display each recorded session during a given timespan

All three commands share these options:

- `--project` and `--ignore-project` accept a name, a unique part of a name, an ID or a UUID, also of closed projects. A value that matches no project or several projects is an error.
- `--current` includes the running frame. `report` and `aggregate` count its time until now.
- `--csv` and `--json` print times in your local time zone. Durations are in seconds.

`report --csv` lists the same time per project, per activity and per issue key. The last column, `level`, contains `project`, `activity` or `issue_key`. Add up the rows of one level only.

Warnings and errors are printed to stderr. The pager only opens if the output is a terminal.

#### User & Configuration

- **user** - Display current user information or initialize a new user
- **roles** - Display available roles for the current user
- **config** - Get and set configuration options
- **refresh** - Refresh all data (user data, projects, and activities) from Zebra API

#### Backup & Restore

- **backup** - Backup frames, timesheets, local projects, tasks, the configuration and the running frame (automatic daily backups enabled)
- **restore** - Restore from a backup (`--type=frames`, `timesheets`, `local-projects`, `tasks`, `config` or `current-frame`)
- **delete-backup** - Delete a backup, or all backups older than a number of days (`--older-than=30`). The newest backup of each type is always kept.

#### Installation & Maintenance

- **install** - Install Zebra for the current user: a downloaded PHAR or executable installs itself, the source is built first
- **setup** - Set the URL and the token of the Zebra API and test the connection
- **self-update** - Update the installed PHAR or standalone executable to the latest release (`--check` only checks)
- **completion** - Dump the shell completion script
- **migrate-frames** - Migrate frames from the old storage format
- **migrate-timesheets** - Migrate timesheets from the old storage format

### Getting Help

For detailed usage information and available options for any command, use:

```bash
zebra <command> --help
```

For example:

```bash
zebra start --help
zebra add --help
zebra report --help
```

### Example Output

Here's an example of time tracking entries displayed by Zebra:

```
+----------+---------------+----------+---------------------+--------------------------------------------------------------------------+
| UUID     | Time frame    | Duration | Activity            | Description                                                              |
+----------+---------------+----------+---------------------+--------------------------------------------------------------------------+
| 673669d4 | 08:32 - 08:40 | 7m       | proj_minor          | PROJ-560/PROJ-602: Kicked off the day by power-reviewing returned        |
|          |               |          |                     | tickets to keep momentum high.                                           |
| 80f79d41 | 08:40 - 08:43 | 3m       | proj_minor          | PROJ-560: Tackled a login glitch for Alex — quick diagnosis, quick fix.  |
| 227fbdb2 | 08:43 - 08:48 | 4m       | proj_support        | Helped Sam jump-start ddev after a few hiccups — rapid-fire support.     |
| 666b2daa | 08:48 - 09:00 | 12m      | administration      | Strategic sync with Lara about a recent incident; captured Kai's sharp   |
|          |               |          |                     | insights on development direction.                                       |
| e36be0ed | 09:00 - 09:40 | 40m      | proj_minor          | PROJ-560: Continued hunting down Alex's login issue — deeper dives,      |
|          |               |          |                     | broader checks.                                                          |
| 476357de | 09:52 - 10:36 | 43m      | proj_minor          | PROJ-560: Investigated a stubborn login failure on dev environment.      |
|          |               |          |                     | Reproduced sessions, probed configs, and narrowed down server-side       |
|          |               |          |                     | suspicions.                                                              |
| b47d080e | 10:36 - 11:27 | 51m      | proj_minor          | PROJ-560: Reconstructed the issue locally using Apache. Identified a     |
|          |               |          |                     | likely conflict with the shield module. Tested alternative approaches    |
|          |               |          |                     | and authentication setups.                                               |
| a09ac150 | 11:27 - 11:37 | 10m      | proj_minor          | PROJ-602: Integrated ticket feedback — polishing edges for smooth UX.    |
| 669a4afb | 11:37 - 12:14 | 36m      | proj_minor          | PROJ-560: Shield disabled, mystery persists. Diving deeper into root     |
|          |               |          |                     | causes.                                                                  |
| 868b7128 | 12:48 - 12:57 | 8m       | proj_minor          | PROJ-560: Experimented with a Symfony component downgrade to rule out    |
|          |               |          |                     | regression issues.                                                       |
| d60d4d90 | 12:57 - 13:27 | 29m      | administration       | High-energy sync with D. Rivera on modern developer workflows and AI's  |
|          |               |          |                     | role in shaping them.                                                    |
| 502f00dd | 13:27 - 13:47 | 20m      | edu                 | Research dive — exploring emerging patterns and tooling.                 |
| e590e4d2 | 13:47 - 14:23 | 35m      | proj_minor          | PROJ-602: Delivered feedback integration with a sharper, cleaner         |
|          |               |          |                     | implementation.                                                          |
| 033c5331 | 14:23 - 15:00 | 37m      | proj_minor          | PROJ-560: Tracked login failure to a custom redirect. Untangled session  |
|          |               |          |                     | flow so users regain seamless access.                                    |
| 4eaa1473 | 15:17 - 17:22 | 2h 5m    | proj_minor          | PROJ-601: Engineered a robust filename override solution — aligning UX,  |
|          |               |          |                     | backend rules, and editor behaviour.                                     |
| 6322b1fe | 17:22 - 17:32 | 9m       | proj_minor          | PROJ-601: Finalised refinements for the filename override mechanism.     |
| 69aadede | 17:32 - 17:40 | 7m       | administration      | Logged and wrapped up the day's achievements — timesheet complete.       |
+----------+---------------+----------+---------------------+--------------------------------------------------------------------------+
```

### Configuration

Configuration is stored in `~/.config/zebra/config.json`. Use the `config` command to manage settings:

```bash
zebra config --help
```

## Development

### Project Structure

```
zebra/
├── bin/                 # CLI entry points
├── src/                 # Source code
│   ├── Activity/        # Activity domain
│   ├── Backup/          # Backup and restore of the data files
│   ├── Cache/           # Cache management
│   ├── Client/          # HTTP client and API exceptions
│   ├── Command/         # CLI commands
│   ├── Config/          # Configuration management
│   ├── EntityKey/       # Entity key handling
│   ├── Exception/       # Custom exceptions
│   ├── FileStorage/     # File storage abstractions
│   ├── Frame/           # Frame domain
│   ├── Project/         # Project domain
│   ├── Report/          # Reporting services
│   ├── Role/            # Role domain
│   ├── Task/            # Task domain
│   ├── Timesheet/       # Timesheet domain
│   ├── Timezone/        # Timezone formatting
│   ├── Track/           # Time tracking logic
│   ├── Update/          # Self-update of the PHAR
│   ├── User/            # User domain
│   └── Uuid/            # UUID handling
├── tests/               # Test suite
├── build/               # Built PHAR files
└── vendor/              # Composer dependencies
```

### Architecture

Zebra follows a clean architecture pattern with:

- **Repository Pattern**: Data access abstraction
- **Dependency Injection**: Constructor injection with readonly properties
- **Factory Pattern**: Object creation factories
- **File Storage**: File-based persistence extending `AbstractFileStorage`
- **Interface-First Design**: Interfaces defined before implementations

### Code Style

This project follows **PSR-12 Extended Coding Style Guide**:

- PHP 8.4+ with strict types (`declare(strict_types=1);`)
- PSR-12 formatting standards
- All files must have `declare(strict_types=1);` at the top
- One newline at the end of files (no more, no less)

#### Check Code Style

```bash
composer run phpcs-check
```

#### Auto-fix Code Style Issues

```bash
composer run phpcbf-fix
```

### Static Analysis

Run PHPStan for static analysis:

```bash
composer run phpstan
```

Generate a baseline (for first-time setup):

```bash
composer run phpstan-baseline
```

### Testing

Run the test suite:

```bash
composer run test
```

The tests use a temporary home directory, so they never touch your own data in `~/.zebra`.

Generate test coverage report:

```bash
composer run test-coverage
```

Coverage report will be generated in `coverage/` directory.

**Note:** Code coverage requires a PHP coverage driver, either **PCOV** (recommended for performance) or **Xdebug**.

Install PCOV (recommended):

```bash
# Debian/Ubuntu
sudo apt-get install php-pcov

# Or via PECL
pecl install pcov
```

Install Xdebug:

```bash
# Debian/Ubuntu
sudo apt-get install php-xdebug

# Or via PECL
pecl install xdebug
```

After installation, restart your PHP CLI or ensure the extension is enabled in your PHP configuration.

### Development Workflow

1. **Make Changes**: Edit source code following PSR-12 standards
2. **Check Style**: Run `composer run phpcs-check`
3. **Fix Style**: Run `composer run phpcbf-fix` if needed
4. **Run Tests**: Run `composer run test` to ensure all tests pass
5. **Test Coverage**: Run `composer run test-coverage` to generate coverage reports
6. **Static Analysis**: Run `composer run phpstan` to catch type errors
7. **Security**: Run `composer audit` to check the dependencies for known vulnerabilities

### Releasing

1. Set the new version in `src/Version.php` and merge it to `main`
2. Tag that commit with the same version and push the tag: `git tag v1.2.3 && git push origin v1.2.3`

The [release workflow](.github/workflows/release.yml) then runs the tests, builds the PHAR and the standalone executables and publishes them in the GitHub release, where `zebra self-update` finds them.

The standalone executables consist of a PHP runtime, built with [static-php-cli](https://github.com/crazywhalecc/static-php-cli), followed by the PHAR. Security fixes of PHP reach their users only with a new Zebra release: raise `PHP_VERSION` in the [workflow](.github/workflows/standalone.yml) and release a patch version.

## Dependencies

### Runtime Dependencies

- **nesbot/carbon**: Date/time handling (normalized to UTC)
- **guzzlehttp/guzzle**: HTTP client for API communication
- **vlucas/phpdotenv**: Environment variable management
- **symfony/console**: CLI framework

### Development Dependencies

- **phpunit/phpunit**: Testing framework
- **phpstan/phpstan**: Static analysis
- **squizlabs/php_codesniffer**: Code style checking
- **slevomat/coding-standard**: Additional code style rules
- **humbug/box**: PHAR building tool
- **mikey179/vfsstream**: Virtual filesystem for testing
- **roave/security-advisories**: Blocks the installation of packages with known vulnerabilities

## Configuration Storage

- **Application Config**: `~/.config/zebra/config.json`
- **Cache**: `~/.cache/zebra/` (managed automatically)
- **Frames**: `~/.zebra/frames.json` and `~/.zebra/current_frame.json` (managed automatically)
- **Timesheets**: `~/.zebra/timesheets.json` (managed automatically)
- **Local Projects**: `~/.zebra/local-projects.json` (managed automatically)
- **Tasks**: `~/.zebra/tasks.json` (managed automatically)
- **Backups**: `~/.zebra/backups/` (managed automatically)

## Timezone Handling

All timestamps are normalized to UTC internally. The application uses the `TZ` environment variable to display times in your local timezone. Make sure to set `TZ` to a valid timezone identifier.

## API Integration

Zebra integrates with the Zebra API for:

- User authentication and information
- Project synchronization
- Activity management
- Timesheet synchronization (push/pull)

API requests are authenticated using the `ZEBRA_TOKEN` environment variable and use the `ZEBRA_BASE_URI` environment variable to determine the API endpoint. Use the `refresh` command to synchronize user data, projects, and activities from the API.

## Troubleshooting

### Xdebug Warning

If you see a warning about Xdebug being enabled, you can:

- Disable Xdebug: `php -d xdebug.mode=off bin/zebra`
- Suppress the warning: `ZEBRA_SILENT_XDEBUG_WARNING=1 bin/zebra`

### Missing Environment Variables

If you get errors about missing `ZEBRA_TOKEN`, `ZEBRA_BASE_URI`, or `TZ`:

1. Ensure the variables are exported in your shell (`echo $ZEBRA_BASE_URI`)
2. If you use a `.env` file, check that it is in the right place (see [Configuration](#configuration))

**Note**: The application starts without `ZEBRA_TOKEN` or `ZEBRA_BASE_URI`, but prints a warning, and commands that need the API will fail.

### PHAR Execution Issues

If running from PHAR:

- Ensure the PHAR file has execute permissions: `chmod +x build/zebra`
- Export the environment variables, or put them into `~/.config/zebra/.env`

### Damaged Data Files

If a command stops with the message that a file is damaged, Zebra could not read one of its data files. It leaves the file unchanged, so that nothing gets lost. Repair the JSON by hand, or restore your data with `zebra restore`.

### Backup Issues

- Backups are automatically created daily when you run any command
- Manual backups can be created with `zebra backup`
- If a data file is damaged, the automatic backup is incomplete and Zebra shows a warning until you repair or restore the file
- Use `zebra restore` to restore from a backup, for example `zebra restore --type=frames`. Zebra first makes a backup of the current file.
- Restored timesheets keep their link to Zebra if they were pushed after the backup. Read the warnings before the next push, because some entries may already be in Zebra.
- A running frame can only be restored when no other frame is running
- Backup files are stored in `~/.zebra/backups/` with names like `frames-2025-01-31_08-00-00-UTC.json`
- Before a migration of old data, Zebra also makes a backup

## License

This project is licensed under the GNU General Public License v3.0 (GPL-3.0). See the [LICENSE](LICENSE) file for details.

An [additional permission](LICENSE-EXCEPTION.md) allows combining Zebra with the PHP runtime, as in the standalone executables.

## Author

Trent Crawford (trent.crawford+zebra@liip.ch)
