#!/usr/bin/env bash
# Run panel checks in a disposable container of the development image.
#
# The source is streamed into the container with tar instead of being bind
# mounted: on Docker Desktop for Windows (and macOS) every file a PHP test run
# touches through a bind mount crosses the host file share, which made the
# suite many times slower. See docs/guides/docker-tests.md.
#
# The container starts from an empty environment (`env -i`), so the variables
# of the development stack never reach the tests, and it never touches the
# development database.
#
# Usage, from the repository root or a worktree of it:
#   deploy/docker/run-tests.sh                         # php artisan test
#   deploy/docker/run-tests.sh --filter=DashboardTest  # extra arguments for it
#   CMD='composer ci:check' deploy/docker/run-tests.sh
#   CMD='npm run test' deploy/docker/run-tests.sh
#
# Settings:
#   IMAGE      image to run (default proxmotion-dev-app, built by deploy/docker/compose.yml)
#   VENDOR     volume holding vendor/ (default proxmotion-dev_vendor)
#   NODE       volume holding node_modules/ (default proxmotion-dev_node-modules)
#   BUILD_FROM a panel/ directory whose public/build is used when this one has none
set -euo pipefail

repo=$(cd "$(dirname "$0")/../.." && pwd)
panel="$repo/panel"
image=${IMAGE:-proxmotion-dev-app}
vendor=${VENDOR:-proxmotion-dev_vendor}
node=${NODE:-proxmotion-dev_node-modules}
cmd=${CMD:-php artisan test}

# Feature tests resolve Inertia pages from the Vite manifest.
if [ ! -f "$panel/public/build/manifest.json" ] && [ -n "${BUILD_FROM:-}" ]; then
  mkdir -p "$panel/public"
  cp -R "$BUILD_FROM/public/build" "$panel/public/"
fi

args=""
if [ "$#" -gt 0 ]; then
  args=$(printf '%q ' "$@")
fi
key="base64:$(head -c 32 /dev/urandom | base64)"

# Include repository fixtures used by installer, API and extension trust tests. Only
# source files known to git (including this worktree's new files) are copied;
# local dependencies, caches and deployment environments stay on the host.
assets=()
if [ -d "$panel/public/build" ]; then
  assets=(panel/public/build)
fi

git -C "$repo" ls-files --cached --others --exclude-standard -z -- panel deploy docs .github extensions/catalog.json |
  while IFS= read -r -d '' file; do
    case "${file##*/}" in
      .env|.env.*) [[ "$file" == *.example ]] || continue ;;
    esac
    printf '%s\0' "$file"
  done |
  tar -C "$repo" --null -T - -cf - "${assets[@]}" |
  docker run --rm -i --user 0 \
    -v "$vendor:/w/panel/vendor:ro" -v "$node:/w/panel/node_modules" \
    --entrypoint sh "$image" -c "
      set -e
      mkdir -p /w
      tar -C /w -xf -
      mkdir -p /w/panel/storage/logs /w/panel/storage/framework/cache/data /w/panel/storage/framework/sessions /w/panel/storage/framework/views
      cd /w/panel
      exec env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/tmp APP_KEY=$key sh -c \"$cmd $args\""
