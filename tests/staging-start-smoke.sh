#!/bin/sh
set -eu

project_root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
startup="$project_root/scripts/render-staging-start.sh"
scratch=$(mktemp -d "${TMPDIR:-/tmp}/siddes-staging-test.XXXXXXXX")
cleanup() {
    rm -f "$scratch/php" "$scratch/frankenphp"
    rmdir "$scratch"
}
trap cleanup EXIT HUP INT TERM

cat > "$scratch/php" <<'EOF'
#!/bin/sh
if [ "${1:-}" = -r ]; then
    cat >/dev/null
    printf '%s' '$2y$10$.....................................................'
fi
exit 0
EOF
cat > "$scratch/frankenphp" <<'EOF'
#!/bin/sh
test "$APP_ENV" = staging
test "$APP_DEBUG" = false
test "$RUN_MIGRATIONS" = false
test "$MESSAGING_ENABLED" = false
test "$CLOUDINARY_ENABLED" = false
test "$MAIL_MAILER" = array
test "$QUEUE_CONNECTION" = null
test "$AI_WRITER_ENABLED" = false
test "$GEMINI_ENABLED" = false
test "$FILESYSTEM_DISK" = local
test -z "$GROQ_API_KEY"
test -z "$GEMINI_API_KEY"
test -z "$OPENROUTER_API_KEY"
test -z "${STAGING_BASIC_PASSWORD+x}"
test "$1" = run
EOF
chmod +x "$scratch/php" "$scratch/frankenphp"
PATH="$scratch:$PATH"; export PATH
unset STAGING_BASIC_USER STAGING_BASIC_HASH
if sh "$startup" >/dev/null 2>&1; then echo 'Missing credentials were accepted' >&2; exit 1; fi
STAGING_BASIC_USER='bad user'; STAGING_BASIC_HASH='invalid'; export STAGING_BASIC_USER STAGING_BASIC_HASH
if sh "$startup" >/dev/null 2>&1; then echo 'Invalid username was accepted' >&2; exit 1; fi
STAGING_BASIC_USER='test-user'; export STAGING_BASIC_USER
if sh "$startup" >/dev/null 2>&1; then echo 'Invalid password hash was accepted' >&2; exit 1; fi
STAGING_BASIC_HASH='$2y$10$.....................................................'; export STAGING_BASIC_HASH
GROQ_API_KEY=synthetic GEMINI_API_KEY=synthetic OPENROUTER_API_KEY=synthetic; export GROQ_API_KEY GEMINI_API_KEY OPENROUTER_API_KEY
sh "$startup"
unset STAGING_BASIC_HASH
STAGING_BASIC_PASSWORD=short; export STAGING_BASIC_PASSWORD
if sh "$startup" >/dev/null 2>&1; then echo 'Short password was accepted' >&2; exit 1; fi
STAGING_BASIC_PASSWORD=synthetic-test-password; export STAGING_BASIC_PASSWORD
sh "$startup"
echo 'Staging startup checks passed (synthetic credentials).'
