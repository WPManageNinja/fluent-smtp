#!/bin/bash

# Exit immediately if a command exits with a non-zero status
set -e

echo "🚀 Starting Build Process..."

# 0. Check Node before anything destructive runs.
#
# This has to come first. `pnpm run build` clears assets/ in its boot pass and
# only then compiles the app, so on an unsupported Node the boot pass succeeds,
# empties the directory, and the app pass dies on the first Vue SFC with
# `crypto.hash is not a function`. That leaves the checkout with no app bundle
# and no CSS - a plugin with no UI - and no zip to show for it.
#
# The range is Vite 7's own (^20.19.0 || >=22.12.0), not "20 or newer": 21.x and
# 22.0-22.11 are outside it, and a looser check here would just move the same
# failure a few seconds later.
if ! command -v node > /dev/null 2>&1; then
    echo "❌ node not found on PATH. FluentSMTP builds require Node ^20.19.0 || >=22.12.0."
    exit 1
fi

NODE_RAW=$(node -v)                      # v20.19.0
NODE_VER=${NODE_RAW#v}
NODE_MAJOR=${NODE_VER%%.*}
NODE_REST=${NODE_VER#*.}
NODE_MINOR=${NODE_REST%%.*}

NODE_OK=0
if [ "$NODE_MAJOR" -eq 20 ] && [ "$NODE_MINOR" -ge 19 ]; then
    NODE_OK=1
elif [ "$NODE_MAJOR" -eq 22 ] && [ "$NODE_MINOR" -ge 12 ]; then
    NODE_OK=1
elif [ "$NODE_MAJOR" -ge 23 ]; then
    NODE_OK=1
fi

if [ "$NODE_OK" -ne 1 ]; then
    echo "❌ Node $NODE_VER is not supported by this build."
    echo "   Vite 7 requires ^20.19.0 || >=22.12.0 (21.x and 22.0-22.11 are excluded)."
    echo "   Nothing has been modified. Switch Node and re-run:"
    echo "     nvm use            # reads .nvmrc"
    exit 1
fi

echo "✅ Node $NODE_VER"

# 0b. The committed autoloader must be the --no-dev one.
#
# vendor/composer/ is committed so a git checkout boots without Composer. Steps 2
# and 4 below both rewrite those files, and step 4 leaves the dev version behind,
# which is how a dev autoloader (PHPStan's bootstrap in $files) got committed once
# and made every fresh clone fatal (#436). Checked first, before anything runs.
if [ -f "tests/lint/committed-autoloader.php" ]; then
    php tests/lint/committed-autoloader.php
fi

# 1. Build Frontend
#
# The dependencies are installed here, from the committed lockfile, rather than
# assumed to be present. `npx vite` on a checkout without node_modules does not
# fail - it fetches whatever version of Vite the registry currently serves, which
# is how a release could be built with a different major of the bundler than the
# one this was tested against. `--frozen-lockfile` makes that impossible.
if [ -f "package.json" ]; then
    # Resolved once and reused. The fallback exists for a machine with no pnpm on
    # PATH, so every later call has to go through it too.
    if command -v pnpm > /dev/null 2>&1; then
        PNPM="pnpm"
    else
        PNPM="corepack pnpm"
    fi

    echo "📦 Installing Frontend Dependencies..."
    $PNPM install --frozen-lockfile

    echo "📦 Building Frontend..."
    # The pinned local Vite, not whatever `npx` would fetch from the registry.
    $PNPM run build
else
    echo "⚠️ package.json not found, skipping frontend build."
fi

# 2. Optimize Backend (Remove Dev Dependencies)
echo "🧹 Optimizing Composer for Production..."
# Using --no-dev to remove phpstan etc.
# Using --classmap-authoritative for maximum performance as discussed
composer install --no-dev --optimize-autoloader --classmap-authoritative

# 2b. Directory guards for the generated folders
#
# Every source folder carries an index.php so a server that lists directories
# shows nothing. assets/ and vendor/ are generated (and gitignored), so theirs
# have to be written here: each build empties them, and 2.4.5 was the release
# where they had to be put back by hand in SVN.
#
# Empty folders go first. `composer --no-dev` leaves an empty vendor/bin behind,
# which would otherwise ship holding nothing but its guard.
echo "🛡️ Adding index.php guards to assets/ and vendor/..."
find assets vendor -type d -empty -delete
find assets vendor -type d | while read -r dir; do
    if [ ! -f "$dir/index.php" ]; then
        echo "<?php // silence is golden" > "$dir/index.php"
    fi
done

# 3. Create Zip
ZIP_NAME="fluent-smtp.zip"
echo "🤐 Creating $ZIP_NAME..."

# Remove previous build if exists
rm -f $ZIP_NAME

# Create the zip file excluding development files and folders
# We use -r for recursive, and -x to exclude patterns
#
# Dot-entries are excluded as a class rather than named one at a time. Listing
# them individually meant that every new tool dropping a dot-directory in here
# shipped to wordpress.org until somebody noticed - .gstack/ went out that way.
# Nothing the plugin needs at runtime begins with a dot.
zip -r $ZIP_NAME . \
    -x ".*" \
    -x "*/.*" \
    -x "node_modules/*" \
    -x "tests/*" \
    -x "svn/*" \
    -x "resources/*" \
    -x "build.sh" \
    -x "phpstan.neon" \
    -x "translation.node.js" \
    -x "vitest.config.mjs" \
    -x "vite.config.mjs" \
    -x "tailwind.config.js" \
    -x "postcss.config.js" \
    -x "package.json" \
    -x "package-lock.json" \
    -x "pnpm-lock.yaml" \
    -x "composer.lock" \
    -x "README.md" \
    -x "CLAUDE.md" \
    -x "TESTING_INSTRUCTIONS.md" \
    -x "research/*" \
    -x "internal_docs/*" \
    -x "_docs/*"

echo "✅ Build Created: $ZIP_NAME"

# 4. Restore Dev Dependencies
echo "🔄 Restoring Dev Dependencies..."
composer install

# The dev install rewrote the committed autoloader files for the local tools.
# They are left that way for PHPStan, but must not be committed.
if ! git diff --quiet -- vendor/composer/ 2>/dev/null; then
    echo "ℹ️  vendor/composer/ now holds the dev autoloader for local tools. Do not commit it:"
    echo "   the committed copy stays --no-dev (tests/lint/committed-autoloader.php)."
fi

# 5. Verify the archive
# The exclusion list is a denylist, so anything new is included by default and
# is only caught by someone reading the zip. This fails the build instead.
#
# The second pattern is the same idea for a class rather than a list: every
# markdown file that lives beside the plugin's own root files is repository
# documentation, never something WordPress loads, and a new one used to ship
# until somebody read the archive. Naming them one at a time is how
# TESTING_INSTRUCTIONS.md went out.
echo "🔍 Verifying $ZIP_NAME..."
LEAKED=$(unzip -Z1 "$ZIP_NAME" | grep -E '^(\.|node_modules/|tests/|resources/|research/|internal_docs/|_docs/|svn/)|^[^/]+\.md$' || true)

if [ -n "$LEAKED" ]; then
    echo "❌ Development files found in $ZIP_NAME:"
    echo "$LEAKED" | sed 's/^/     /'
    echo "   Add them to the exclusion list in build.sh and rebuild."
    exit 1
fi

# assets/ is gitignored but generated by step 1, so an empty one means the
# frontend build silently did nothing and the zip ships a plugin with no UI.
if [ -z "$(unzip -Z1 "$ZIP_NAME" | grep '^assets/')" ]; then
    echo "❌ $ZIP_NAME contains no assets/ - the frontend build did not run."
    exit 1
fi

# Step 2 strips the dev PHP dependencies, but nothing downstream confirmed it.
# The denylist above does not name vendor/, so a step 2 that silently did nothing
# would ship phpstan and its tree to wordpress.org.
DEV_DEPS=$(unzip -Z1 "$ZIP_NAME" | grep -E '^vendor/(phpstan|bin/phpstan)' || true)

# The autoloader can still name a dev package after its folder is gone, and a
# $files entry pointing at it fatals on load.
if unzip -p "$ZIP_NAME" 'vendor/composer/autoload_*.php' | grep -qE 'phpstan/|szepeviktor|SzepeViktor|php-stubs/'; then
    DEV_DEPS="${DEV_DEPS}
vendor/composer/autoload_*.php still references a dev package"
fi

if [ -n "$DEV_DEPS" ]; then
    echo "❌ Development PHP dependencies found in $ZIP_NAME:"
    echo "$DEV_DEPS" | sed 's/^/     /'
    echo "   Step 2 did not strip them. Check the composer install output above."
    exit 1
fi


# Step 2b writes a guard into every generated folder. A folder in the zip under
# assets/ or vendor/ without one means that step was skipped or broke.
UNGUARDED=$(unzip -Z1 "$ZIP_NAME" | grep -E '^(assets|vendor)/(.*/)?$' | while read -r dir; do
    unzip -Z1 "$ZIP_NAME" | grep -qxF "${dir}index.php" || echo "$dir"
done)

if [ -n "$UNGUARDED" ]; then
    echo "❌ Folders without an index.php guard in $ZIP_NAME:"
    echo "$UNGUARDED" | sed 's/^/     /'
    echo "   Step 2b did not write them. Check its output above."
    exit 1
fi

echo "🎉 Build Complete! You can now upload $ZIP_NAME to WordPress."
