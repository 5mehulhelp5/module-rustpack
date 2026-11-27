#!/bin/sh
# Fail unless the direct dependencies are exactly the closed list below, unsafe_code is forbidden with
# no attribute allowing it, and the runtime graph stays under the cap. One line per failure on stderr.
# usage: dev/depcheck.sh
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
allowed='brotli clap oxc_allocator oxc_ast oxc_parser oxc_span quick-xml serde serde_json sha2'
# oxc_diagnostics pulls textwrap and the icu_* segmenter, brotli 3 crates (98 with proc-macros); the cap
# leaves room for patch releases, not for a new direct dependency.
cap=100
status=0
fail() { echo "depcheck: $*" >&2; status=1; }

[ -r "$here/Cargo.toml" ] || { echo "depcheck: cannot read $here/Cargo.toml" >&2; exit 1; }

deps=$(awk '
  /^[[:space:]]*\[/ { in_deps = ($0 ~ /^[[:space:]]*\[dependencies\][[:space:]]*$/); next }
  in_deps && /^[[:space:]]*[A-Za-z0-9_-]+[[:space:]]*=/ { sub(/[[:space:]]*=.*/, ""); gsub(/[[:space:]]/, ""); print }
' "$here/Cargo.toml" | LC_ALL=C sort | tr '\n' ' ' | sed 's/ $//')
[ "$deps" = "$allowed" ] || fail "[dependencies] are \"$deps\", expected \"$allowed\""

tables='^[[:space:]]*\[(dependencies\.|target\.[^]]*dependencies|build-dependencies|dev-dependencies)'
if grep -qE "$tables" "$here/Cargo.toml"; then
  grep -nE "$tables" "$here/Cargo.toml" | while IFS= read -r line; do echo "depcheck: Cargo.toml:$line: dependency table outside [dependencies]" >&2; done
  status=1
fi

grep -qE '^unsafe_code[[:space:]]*=[[:space:]]*"forbid"' "$here/Cargo.toml" || fail "Cargo.toml: unsafe_code must be \"forbid\""
for pattern in 'unsafe {' 'unsafe fn' 'unsafe impl' 'libc::'; do
  hits=$(grep -rnF -- "$pattern" "$here/src" "$here/tests" 2>/dev/null || true)
  if [ -n "$hits" ]; then
    echo "$hits" | while IFS= read -r line; do echo "depcheck: '$pattern' in ${line#"$here"/}" >&2; done
    status=1
  fi
done
# any attribute naming unsafe_code other than deny/forbid (allow, expect, cfg_attr, lists): zero allowed
hits=$(grep -rnE '#!?\[[^]]*unsafe_code' "$here/src" "$here/tests" 2>/dev/null | grep -vE '#!\[(deny|forbid)\(unsafe_code\)\]' || true)
if [ -n "$hits" ]; then
  echo "$hits" | while IFS= read -r line; do echo "depcheck: unsafe_code attribute in ${line#"$here"/}" >&2; done
  status=1
fi

n=$("$here/dev/cargo.sh" depcheck tree --locked -e normal --prefix none 2>/dev/null | sed 's/ (\*)//' | sort -u | wc -l)
echo "runtime crates (incl. rustpack itself): $n (cap $cap)"
[ "$n" -gt 0 ] || fail "cargo tree failed"
[ "$n" -le "$cap" ] || fail "runtime graph has $n crates, cap $cap"
exit "$status"
