#!/usr/bin/env bash
# Code-only Form2Email synchronization. No mirror, no server-state deletion.
set -euo pipefail
export LC_ALL=C
cd "$(dirname "$0")"

die() { echo "sync: $*" >&2; exit 1; }
MODE=dry-run
MODE_SEEN=0
LOCAL_DEST=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run|--apply)
      [[ "$MODE_SEEN" == 0 ]] || die "choose exactly one mode"
      MODE="${1#--}"; MODE_SEEN=1; shift ;;
    --local-destination)
      [[ $# -ge 2 && -z "$LOCAL_DEST" && "$2" == /* && "$2" != "/" ]] || die "provide one absolute local fixture directory"
      LOCAL_DEST="$2"; shift 2 ;;
    -h|--help)
      echo "Usage: ./sync.sh [--dry-run | --apply] [--local-destination /absolute/test-directory]"
      echo "Dry run is the default. Apply only after reviewing the plan; no deletions."
      exit 0 ;;
    *) die "unknown argument: $1" ;;
  esac
done

# Deliberate runtime-only allowlist: no config.php, config.sample.php, .env,
# vendor/, composer files, diagnostics, repository metadata or arbitrary state.
# Add new runtime paths deliberately; provision missing destination files
# separately with the site's verified ownership before code-only sync.
FILES=(index.php mailer.php mailer_native.php mailer_phpmailer.php src/functions.php src/ratelimit.php)
[[ -d src && ! -L src ]] || die "source src/ must be a real directory"
for file in "${FILES[@]}"; do
  [[ -f "$file" && ! -L "$file" ]] || die "missing or non-regular source file: $file"
done

RSYNC_BIN="${RSYNC_BIN:-$(command -v rsync || true)}"
[[ -n "$RSYNC_BIN" ]] || die "GNU rsync required (on macOS: brew install rsync)"
rsync_version="$("$RSYNC_BIN" --version 2>/dev/null)" || die "cannot run rsync"
[[ "$rsync_version" == "rsync  version"* ]] || die "GNU rsync required (on macOS: brew install rsync)"

# Inspect only the metadata of the exact destination runtime files. Do not
# read the server's configuration or secret contents. The same check is used
# for a local fixture and the real remote target.
inspect_destination() {
  local root="$1"; shift
  local file meta owner="" candidate
  [[ -d "$root" && ! -L "$root" && -d "$root/src" && ! -L "$root/src" ]] || {
    echo "sync: destination root and src/ must be real existing directories" >&2; return 1;
  }
  local metas=()
  for file in "$@"; do
    [[ -f "$root/$file" && ! -L "$root/$file" ]] || {
      echo "sync: destination must already contain a regular file: $file" >&2; return 1;
    }
    if [[ "$(uname -s)" == Darwin ]]; then
      meta="$(stat -f '%u:%g:%Lp' "$root/$file")" || return 1
    else
      meta="$(stat -c '%u:%g:%a' "$root/$file")" || return 1
    fi
    [[ "$meta" =~ ^[0-9]+:[0-9]+:[0-7]+$ ]] || return 1
    candidate="${meta%:*}"
    if [[ -z "$owner" ]]; then owner="$candidate"; fi
    [[ "$candidate" == "$owner" ]] || {
      echo "sync: runtime ownership differs; do not guess a common UID/GID" >&2; return 1;
    }
    metas+=("$file|${meta##*:}")
  done
  printf '%s\n' "$owner" "${metas[@]}"
}

REMOTE_HOST="root@reisinger.pictures"
REMOTE_ROOT="/home/webadmin/websites/form.reisinger.pictures"
SSH_OPTS=(-o BatchMode=yes -o StrictHostKeyChecking=yes -o UpdateHostKeys=no -o ConnectTimeout=10 -o ControlMaster=no -o ControlPath=none -o ControlPersist=no)
if [[ -n "$LOCAL_DEST" ]]; then
  while [[ "$LOCAL_DEST" == */ && "$LOCAL_DEST" != "/" ]]; do LOCAL_DEST="${LOCAL_DEST%/}"; done
  [[ "$LOCAL_DEST" != "/" && "$LOCAL_DEST" != *:* ]] || die "local destination must be a non-root local path"
  [[ -d "$LOCAL_DEST" && "$(cd "$LOCAL_DEST" && pwd -P)" != "$(pwd -P)" ]] || die "fixture destination must differ from source"
  DEST="$LOCAL_DEST/"
  TRANSPORT=()
  inspect() { inspect_destination "$LOCAL_DEST" "${FILES[@]}"; }
else
  DEST="$REMOTE_HOST:$REMOTE_ROOT/"
  TRANSPORT=(--rsh="ssh $(printf '%q ' "${SSH_OPTS[@]}")")
  inspect() {
    # All arguments here are fixed repository/runtime paths, not user input.
    { declare -f inspect_destination; printf 'inspect_destination "$@"\n'; } |
      ssh "${SSH_OPTS[@]}" "$REMOTE_HOST" bash -s -- "$REMOTE_ROOT" "${FILES[@]}"
  }
fi

BEFORE="$(inspect)" || die "destination metadata could not be verified; nothing transferred"
OWNER="${BEFORE%%$'\n'*}"
[[ "$OWNER" =~ ^[0-9]+:[0-9]+$ ]] || die "invalid destination owner evidence"

# Match the verified pre-existing UID/GID on these files ONLY. No -a,
# recursive mirror, --delete, forced chmod or directory metadata updates.
# --existing and --no-implied-dirs prevent creating/replacing unrelated paths.
# Use rsync's staged temporary replacement, not --inplace writes to live PHP.
OPTS=(--relative --files-from=- --existing --no-implied-dirs --omit-dir-times
      --times --checksum --no-perms --owner --group --numeric-ids
      "--chown=$OWNER" --itemize-changes '--out-format=%i|%n')
run_sync() {
  printf '%s\n' "${FILES[@]}" | "$RSYNC_BIN" "${OPTS[@]}" "${TRANSPORT[@]}" "$@" ./ "$DEST"
}

check_plan() {
  local line code name file known
  while IFS= read -r line; do
    [[ -z "$line" ]] && continue
    [[ "$line" == *'|'* ]] || die "unexpected rsync output: refusing apply"
    code="${line%%|*}"; name="${line#*|}"
    known=0
    for file in "${FILES[@]}"; do [[ "$name" != "$file" ]] || known=1; done
    # Only existing regular-file updates or timestamp-only changes are allowed.
    # Deletions, new paths, new types and ownership/permission changes are not.
    [[ "$known" == 1 && "$code" =~ ^[\>.]f.{9}$ && "$code" != *+* && "${code:5:3}" == "..." ]] ||
      die "unexpected rsync plan item: $line"
  done <<< "$1"
}

PLAN="$(run_sync --dry-run)" || die "rsync preflight failed; nothing transferred"
check_plan "$PLAN"
printf 'Code-only dry run (verified runtime UID:GID %s):\n%s\n' "$OWNER" "${PLAN:-No changes.}"
[[ "$(inspect)" == "$BEFORE" ]] || die "destination metadata changed during preflight"
if [[ "$MODE" == dry-run ]]; then
  echo "Dry run complete. Nothing transferred. Use --apply only after reviewing this plan."
  exit 0
fi
[[ -n "$PLAN" ]] || exit 0
RESULT="$(run_sync)" || die "sync failed; check the runtime files before retrying"
check_plan "$RESULT"
printf '%s\n' "$RESULT"
[[ "$(inspect)" == "$BEFORE" ]] || die "destination ownership/mode changed; inspect manually"
REMAINING="$(run_sync --dry-run)" || die "post-sync verification failed"
check_plan "$REMAINING"
[[ -z "$REMAINING" ]] || die "runtime files changed during sync; inspect before retrying"
echo "Code-only sync complete. Server-local files were not in the transfer set."
