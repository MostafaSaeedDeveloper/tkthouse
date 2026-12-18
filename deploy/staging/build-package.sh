#!/usr/bin/env bash
# Builds the TKT House STAGING API release package from the current git commit.
# It only BUILDS a file. It never connects to a server, never deploys, never runs migrations.
#
#   deploy/staging/build-package.sh [out_dir]
#   → out_dir/tkthouse-api-staging-<shortsha>.tar.gz  (+ .sha256)
#
# Contents: committed application code at HEAD, production Composer dependencies (no dev),
# the committed public/ assets, the staging env TEMPLATE (no secrets), this runbook and its check scripts.
# Left out: mobile/, docs/, tests/, .github/, any *.sql dump, .env files, storage contents.
set -euo pipefail
root="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
out="${1:-$root/build/staging-package}"
sha="$(git -C "$root" rev-parse --short=12 HEAD)"
name="tkthouse-api-staging-$sha"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
mkdir -p "$out"

if [ -n "$(git -C "$root" status --porcelain -- . ':!mobile' ':!build')" ]; then
  echo "Working tree has uncommitted changes outside mobile/: package only committed code." >&2
fi

git -C "$root" archive --format=tar --prefix="$name/" HEAD | tar -x -C "$work"
pkg="$work/$name"
rm -rf "$pkg/mobile" "$pkg/docs" "$pkg/tests" "$pkg/.github" "$pkg/phpunit.xml"
find "$pkg" -maxdepth 2 -name '*.sql' -print -delete
find "$pkg" -maxdepth 1 -name '.env' -o -maxdepth 1 -name '.env.*' ! -name '.env.example' ! -name '.env.staging.example' | xargs -r rm -f

(cd "$pkg" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts --quiet)
# No front-end build step: the Blade views use the committed assets under public/ (no @vite), and the repo has no
# JS lockfile, so `npm run build` would not be reproducible. Add it here if the views start using @vite.
# Composer scripts that need a booted app (package:discover) run on the server, after .env exists.

mkdir -p "$pkg/deploy/staging"
cp "$root/deploy/staging/"{RUNBOOK.md,preflight.php,smoke.sh} "$pkg/deploy/staging/"
{
  echo "package:  $name"
  echo "commit:   $(git -C "$root" rev-parse HEAD)"
  echo "branch:   $(git -C "$root" rev-parse --abbrev-ref HEAD)"
  echo "built_at: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "php:      $(php -r 'echo PHP_VERSION;')"
  echo "target:   STAGING ONLY — see deploy/staging/RUNBOOK.md. Not for production."
} > "$pkg/PACKAGE_MANIFEST.txt"

# Safety: no secrets or real dumps in the package.
if find "$pkg" -name '.env' -o -name '*.sql' -o -name '*.jks' -o -name '*.keystore' -o -name 'key.properties' | grep -v '/vendor/' | grep -q .; then
  echo "Refusing: secret-looking or dump files in the package." >&2; exit 1
fi

tar -C "$work" -czf "$out/$name.tar.gz" "$name"
(cd "$out" && sha256sum "$name.tar.gz" > "$name.tar.gz.sha256")
echo "Built $out/$name.tar.gz"
cat "$out/$name.tar.gz.sha256"
