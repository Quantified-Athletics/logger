#!/usr/bin/env bash
# Refresh the vendored Cue rules (#154): copy dist/log_type_rules.json and dist/log_type_cases.json from the
# v<version> tag of Quantified-Athletics/cue into database/data/cue/, and write the version to
# database/data/cue/VERSION. This is the only way those files change; never edit them by hand.
#
#   scripts/vendor-cue.sh 0.29.0
#
# For tests: CUE_VENDOR_SOURCE names a folder to read the two files from instead of the tag, and
# CUE_VENDOR_DEST the folder to write to instead of database/data/cue.
set -euo pipefail

version="${1:-}"
if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]; then
  echo "usage: scripts/vendor-cue.sh <version>, a semver version without the v (e.g. 0.29.0); got '${version}'" >&2
  exit 2
fi

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
dest="${CUE_VENDOR_DEST:-$root/database/data/cue}"
source_dir="${CUE_VENDOR_SOURCE:-}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

fetch() {
  local file="$1"
  if [[ -n "$source_dir" ]]; then
    if [[ ! -f "$source_dir/$file" ]]; then
      echo "$source_dir/$file does not exist; nothing written" >&2
      return 1
    fi
    cp "$source_dir/$file" "$tmp/$file"
  else
    gh api "repos/Quantified-Athletics/cue/contents/dist/${file}?ref=v${version}" \
      -H "Accept: application/vnd.github.raw" > "$tmp/$file"
  fi
}

# Exits non-zero unless the file is a JSON object whose <key> is a non-empty list.
has_non_empty_list() {
  php -r '
    $data = json_decode((string) file_get_contents($argv[1]), true);
    $list = is_array($data) ? ($data[$argv[2]] ?? null) : null;
    exit(is_array($list) && $list !== [] && array_is_list($list) ? 0 : 1);
  ' "$1" "$2"
}

for check in "log_type_rules.json:rules" "log_type_cases.json:cases"; do
  file="${check%%:*}"
  key="${check##*:}"
  fetch "$file"
  if ! has_non_empty_list "$tmp/$file" "$key"; then
    echo "dist/${file} at v${version} is not JSON with a non-empty '${key}' list; nothing written" >&2
    exit 1
  fi
done

mkdir -p "$dest"
for file in log_type_rules.json log_type_cases.json; do
  chmod 644 "$tmp/$file"
  mv "$tmp/$file" "$dest/$file"
done
printf '%s\n' "$version" > "$dest/VERSION"
echo "vendored Cue ${version}'s log-type rules and cases into ${dest#"$root"/}/"
