#!/usr/bin/env bash
# Starts a throwaway board for the browser suite: its own configuration, SQLite
# database, caches and uploads in tests/Browser/.board, sharing the code with the
# repository. Your own config/local.php, database and caches are never touched.
#
#   tests/Browser/board.sh          install afresh, add demo content, serve on :8098
#   BOARD_PORT=9000 tests/Browser/board.sh
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
base="$here/.board"
port="${BOARD_PORT:-8098}"
php="${PHP_BINARY:-php}"

# Only ever this directory, which holds nothing but the throwaway board.
if [ -e "$base" ]; then
  [ -f "$base/.browser-suite" ] || { echo "Refusing to remove $base: it is not a board made by this script." >&2; exit 1; }
  rm -rf -- "${base:?}"
fi
mkdir -p "$base/config" "$base/public/data/avatars" "$base/public/data/appearance" "$base/storage/cache" "$base/storage/logs" "$base/storage/mail"
touch "$base/.browser-suite"
for file in "$root"/config/*.php; do
  [ "$(basename "$file")" = local.php ] || cp "$file" "$base/config/"
done
for dir in src resources database; do ln -s "$root/$dir" "$base/$dir"; done
ln -s "$root/public/assets" "$base/public/assets"
cp "$root/public/index.php" "$base/public/index.php"
cp -R "$root/bin" "$base/bin"

cd "$base"
"$php" bin/inferno install --env development --url "http://127.0.0.1:$port" \
  --db sqlite --db-path "$base/storage/board.sqlite" \
  --title "Browser Test Board" --admin Admin --email admin@example.test --password 'Browser-suite-pass-42' >/dev/null
"$php" bin/inferno demo:seed >/dev/null
# Something in the e-mail log, and a member whose address does not work.
"$php" -r '
  $db = new PDO("sqlite:" . $argv[1]);
  $now = time();
  $member = $db->query("SELECT id, email FROM users WHERE is_staff = 0 ORDER BY id DESC LIMIT 1")->fetch();
  $add = $db->prepare("INSERT INTO mail_log (token, user_id, address, template, status, attempts, code, detail, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, $now, $now)");
  $add->execute([bin2hex(random_bytes(16)), $member["id"], $member["email"], "thread_reply", "bounced", 1, "5.1.1", "550 5.1.1 Recipient address rejected: User unknown"]);
  $add->execute([bin2hex(random_bytes(16)), 0, "visitor@example.test", "contact_reply", "failed", 3, "", "SMTP connection to smtp.example.test:587 failed: Connection timed out"]);
  $add->execute([bin2hex(random_bytes(16)), $member["id"], $member["email"], "digest", "sent", 1, "", ""]);
  $db->exec("UPDATE users SET email_unreachable_at = $now, email_bounce = \"unknown\" WHERE id = " . (int) $member["id"]);
  // Some history for the statistics, up and down with the week.
  $day = $db->prepare("INSERT INTO stats_daily (stat_date, active_members, registrations, posts, threads, reactions) VALUES (?, ?, ?, ?, ?, ?)
    ON CONFLICT (stat_date) DO UPDATE SET active_members = excluded.active_members, posts = excluded.posts, threads = excluded.threads, reactions = excluded.reactions");
  for ($i = 220; $i > 0; $i--) {
    $swing = 1 + sin($i / 7 * 2 * M_PI) / 3 + (220 - $i) / 200;
    $day->execute([gmdate("Ymd", $now - $i * 86400), $i > 150 ? 0 : (int) (14 * $swing), $i % 6 === 0 ? 1 : 0, (int) (37 * $swing), (int) (4 * $swing), (int) (58 * $swing)]);
  }
' "$base/storage/board.sqlite"
# The two made-up languages: long words with accents (en_XA), and right to left (ar_XB).
# And no background tasks behind the pages, which the tests expect to stay as they are.
sed -i "s/'pseudo_locales' => false/'pseudo_locales' => true/; s/'tasks_by_visits' => true/'tasks_by_visits' => false/" "$base/config/app.php"

# PHP takes 2 MB unless told otherwise; the board and its tests take more.
exec "$php" -d upload_max_filesize=12M -d post_max_size=14M -S "127.0.0.1:$port" -t "$base/public" "$base/public/index.php"
