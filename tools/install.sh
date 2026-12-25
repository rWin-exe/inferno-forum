#!/usr/bin/env bash
# Downloads the development tools (PHPUnit, PHPStan) as PHAR archives from
# their official distribution channels and verifies their GPG signatures
# against the publishers' keys using a throwaway keyring.
#
#   tools/install.sh
#
# The archives are git-ignored; this script is the reproducible source.
set -euo pipefail

cd "$(dirname "$0")"

# Pinned versions keep local runs and CI reproducible; bump them deliberately.
PHPUNIT_VERSION="13.4.8"
PHPSTAN_VERSION="2.3.7"

declare -A SOURCES=(
  [phpunit.phar]="https://phar.phpunit.de/phpunit-${PHPUNIT_VERSION}.phar"
  [phpstan.phar]="https://github.com/phpstan/phpstan/releases/download/${PHPSTAN_VERSION}/phpstan.phar"
)
declare -A KEYS=(
  [phpunit.phar]="D8406D0D82947747293778314AA394086372C20A"   # Sebastian Bergmann
  [phpstan.phar]="CA7C2C7A30C8E8E1274A847651C67305FFC2E5C0"   # PHPStan Bot
)

GNUPGHOME="$(mktemp -d)"
export GNUPGHOME
trap 'rm -rf "$GNUPGHOME"' EXIT

for tool in "${!SOURCES[@]}"; do
  url="${SOURCES[$tool]}"
  echo "==> $tool"
  curl -sSfL --retry 3 -o "$tool" "$url"
  curl -sSfL --retry 3 -o "$tool.asc" "$url.asc"
  curl -sSf "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x${KEYS[$tool]}" | gpg --quiet --import
  if ! gpg --status-fd 1 --verify "$tool.asc" "$tool" 2>/dev/null | grep -q "VALIDSIG ${KEYS[$tool]}"; then
    echo "Signature verification FAILED for $tool" >&2
    rm -f "$tool" "$tool.asc"
    exit 1
  fi
  chmod +x "$tool"
  echo "    signature OK (${KEYS[$tool]})"
done
