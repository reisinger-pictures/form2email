#!/usr/bin/env bash
# Real GNU-rsync regression, only temporary synthetic source/destination data.
set -euo pipefail
SCRIPT="$(cd "$(dirname "$0")/.." && pwd)/sync.sh"
TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT
SOURCE="$TMP/source"
DEST="$TMP/destination"
FILES=(index.php mailer.php mailer_native.php mailer_phpmailer.php src/functions.php src/ratelimit.php)
mkdir -p "$SOURCE/src" "$DEST/src" "$SOURCE/vendor" "$DEST/vendor" "$SOURCE/tests" "$DEST/local-state" "$DEST/.git"
cp "$SCRIPT" "$SOURCE/sync.sh"
for file in "${FILES[@]}"; do
  printf 'new %s\n' "$file" > "$SOURCE/$file"
  printf 'old %s\n' "$file" > "$DEST/$file"
  chmod 0640 "$DEST/$file"
done
printf 'local configuration\n' > "$DEST/config.php"
printf 'local environment\n' > "$DEST/.env"
printf 'local alternate secret\n' > "$DEST/.env.production"
printf 'installed dependency\n' > "$DEST/vendor/autoload.php"
printf 'cached request state\n' > "$DEST/local-state/state.txt"
printf 'existing local tooling\n' > "$DEST/.git/config"
printf 'existing config template\n' > "$DEST/config.sample.php"
printf 'existing composer state\n' > "$DEST/composer.lock"
for file in config.php .env .env.production vendor/autoload.php config.sample.php composer.lock tests/debug.php server-diag.sh .DS_Store; do
  printf 'not deployable\n' > "$SOURCE/$file"
done
# Same size and mtime still need a real content check.
printf 'AAAA\n' > "$SOURCE/index.php"
printf 'BBBB\n' > "$DEST/index.php"
touch -r "$SOURCE/index.php" "$DEST/index.php"
snapshot() { (cd "$1" && find . -type f -print0 | sort -z | xargs -0 sha256sum); }
BEFORE="$(snapshot "$DEST")"
METADATA="$(stat -c '%u:%g:%a' "$DEST" "$DEST/src" "$DEST/index.php")"
bash "$SOURCE/sync.sh" --local-destination "$DEST" > "$TMP/default.log"
grep -q 'Dry run complete' "$TMP/default.log"
grep -q '|index.php' "$TMP/default.log"
[[ "$(snapshot "$DEST")" == "$BEFORE" ]]
bash "$SOURCE/sync.sh" --dry-run --local-destination "$DEST" > "$TMP/dry.log"
[[ "$(snapshot "$DEST")" == "$BEFORE" ]]
[[ "$(stat -c '%u:%g:%a' "$DEST" "$DEST/src" "$DEST/index.php")" == "$METADATA" ]]
echo "PASS: default/explicit genuine dry runs make no writes, detect same-size changes"

bash "$SOURCE/sync.sh" --apply --local-destination "$DEST" > "$TMP/apply.log"
grep -q 'Code-only sync complete' "$TMP/apply.log"
for file in "${FILES[@]}"; do cmp "$SOURCE/$file" "$DEST/$file"; done
[[ "$(stat -c '%u:%g:%a' "$DEST" "$DEST/src" "$DEST/index.php")" == "$METADATA" ]]
for file in config.php .env .env.production vendor/autoload.php local-state/state.txt .git/config config.sample.php composer.lock; do
  grep -F "  ./$file" <<< "$BEFORE" | (cd "$DEST" && sha256sum -c --status)
done
for file in tests/debug.php server-diag.sh .DS_Store sync.sh; do [[ ! -e "$DEST/$file" ]]; done
echo "PASS: applies runtime files only, preserves protected config, dependencies, tooling, state and metadata"

# Missing or symlinked destination paths must fail before touching other files.
printf 'third\n' > "$SOURCE/index.php"
rm "$DEST/mailer.php"
if bash "$SOURCE/sync.sh" --apply --local-destination "$DEST"; then exit 1; fi
grep -qx AAAA "$DEST/index.php"
cp "$SOURCE/mailer.php" "$DEST/mailer.php"
mv "$DEST/src/functions.php" "$TMP/functions"
ln -s "$TMP/functions" "$DEST/src/functions.php"
if bash "$SOURCE/sync.sh" --apply --local-destination "$DEST"; then exit 1; fi
grep -qx AAAA "$DEST/index.php"
echo "PASS: missing/symlinked runtime files fail closed"

# Different verified runtime owners must stop before any actual transfer.
rm "$DEST/src/functions.php"; mv "$TMP/functions" "$DEST/src/functions.php"
mkdir "$TMP/meta-bin"
REAL_STAT="$(command -v stat)"
export REAL_STAT
cat > "$TMP/meta-bin/stat" <<'STUB'
#!/usr/bin/env bash
if [[ "${*: -1}" == */mailer.php ]]; then printf '2147483000:2147483000:640\n'; else exec "$REAL_STAT" "$@"; fi
STUB
chmod +x "$TMP/meta-bin/stat"
if PATH="$TMP/meta-bin:$PATH" bash "$SOURCE/sync.sh" --apply --local-destination "$DEST"; then exit 1; fi
grep -qx AAAA "$DEST/index.php"
echo "PASS: inconsistent runtime ownership blocks apply"

# A wrapper can simulate a malformed/deletion rsync plan. This does not replace
# the real-rsync cases above. Ensure even --apply aborts before any actual call.
mkdir "$TMP/bin"
cat > "$TMP/bin/rsync" <<'STUB'
#!/usr/bin/env bash
if [[ "$1" == "--version" ]]; then echo 'rsync  version fixture'; exit 0; fi
for arg in "$@"; do
  if [[ "$arg" == "--dry-run" ]]; then printf '*deleting  |config.php\n'; exit 0; fi
done
echo 'unexpected apply' > "$UNEXPECTED_APPLY"
exit 99
STUB
chmod +x "$TMP/bin/rsync"
if RSYNC_BIN="$TMP/bin/rsync" UNEXPECTED_APPLY="$TMP/unexpected" bash "$SOURCE/sync.sh" --apply --local-destination "$DEST"; then exit 1; fi
[[ ! -e "$TMP/unexpected" ]]
grep -qx AAAA "$DEST/index.php"
echo "PASS: unexpected deletion item blocks apply"
