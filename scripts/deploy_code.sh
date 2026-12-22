#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
before=${1:-}
site_paths=(index.html favicon.ico assets/ donate/ form/ uat/)
root_paths=(index.html favicon.ico assets/ donate/ form/)

# Compare the entire push, including every commit between the two revisions.
if [[ -z "$before" || "$before" =~ ^0+$ ]]; then
  before=$(git hash-object -t tree /dev/null)
fi

changed=$(git diff --name-only "$before" HEAD -- "${site_paths[@]}")
if [[ -z "$changed" ]]; then
  if git diff --quiet "$before" HEAD -- .github/workflows/deploy.yml scripts/deploy_code.sh scripts/hostinger_known_hosts; then
    echo 'No website or deployment files changed.'
    exit 0
  fi
fi
if git diff --quiet "$before" HEAD -- "${root_paths[@]}"; then
  site_paths=(uat/)
  echo 'Deploying UAT files.'
else
  echo 'Deploying all tracked website files.'
fi

remote=u268882229@185.232.14.180
port=65002
known_hosts="$PWD/scripts/hostinger_known_hosts"

build_dir=$(mktemp -d)
trap 'rm -rf -- "$build_dir"' EXIT
git ls-files -z -- "${site_paths[@]}" > "$build_dir/paths"
files=()
while IFS= read -r -d '' path; do
  [[ -f "$path" && ! -L "$path" ]] || { echo "Not a regular file: $path" >&2; exit 1; }
  files+=("$path")
done < "$build_dir/paths"
(( ${#files[@]} > 0 )) || { echo 'No deployable files found.' >&2; exit 1; }

sha256sum -- "${files[@]}" > "$build_dir/.deploy-checksums"
tar -czf "$build_dir/site.tar.gz" -C "$PWD" -- "${files[@]}"
mkdir "$build_dir/payload"
cp "$build_dir/site.tar.gz" "$build_dir/.deploy-checksums" "$build_dir/payload/"
tar -czf "$build_dir/deploy.tar.gz" -C "$build_dir/payload" site.tar.gz .deploy-checksums
checksum=$(sha256sum "$build_dir/deploy.tar.gz")
checksum=${checksum%% *}

remote_script=$(cat <<'REMOTE'
set -euo pipefail
checksum=$1
target="$HOME/domains/milesforsmiles.cnsptaamanora.org/public_html"
[[ -d "$target/uat" && ! -L "$target/uat" ]]
staging=$(mktemp -d)
trap "rm -rf -- \"$staging\"" EXIT
cd "$staging"
cat > deploy.tar.gz
printf '%s  deploy.tar.gz\n' "$checksum" | sha256sum -c -
tar -xzf deploy.tar.gz
mkdir site
tar -xzf site.tar.gz -C site
(cd site && sha256sum -c ../.deploy-checksums)
rsync -rt --checksum --delay-updates -- site/ "$target/"
(cd "$target" && sha256sum -c "$staging/.deploy-checksums")
REMOTE
)

# SSH joins its arguments into a remote shell command.
quoted_script=${remote_script//\'/\'\\\'\'}
ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=15 \
  -o HostKeyAlgorithms=ssh-ed25519 -o GlobalKnownHostsFile=/dev/null \
  -o "UserKnownHostsFile=$known_hosts" \
  -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -p "$port" \
  -- "$remote" "bash -c '$quoted_script' bash '$checksum'" < "$build_dir/deploy.tar.gz"
