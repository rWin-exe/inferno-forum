# Welcome wall (example extension)

An example of what an extension for Inferno Forum can do, using every part of
the extension system once:

| What | Where |
| --- | --- |
| Listens to an event (`MemberJoined`) | `src/WelcomeWall.php`, `src/Wall.php` |
| Fills template hooks with its views, one with data from a provider | `extension.json` (`layout.head`), `src/WelcomeWall.php` |
| Adds a page (`/welcome`) | `src/Controller/WallController.php`, `views/wall.html` |
| Brings its own table, dropped again when it is uninstalled | `migrations/` |
| Brings phrases in English and German | `lang/` |
| Serves a stylesheet | `public/css/wall.css` |
| Adds a cron task and a command (`bin/inferno welcome-wall`) | `src/WelcomeWall.php`, `src/Console/WallCommand.php` |

To try it, copy this directory to `extensions/example/welcome-wall/` in the
board's installation directory and install it in the Admin control panel
(Extensions) or with `bin/inferno extension install example/welcome-wall`.

docs/EXTENSIONS.md describes the extension system.
