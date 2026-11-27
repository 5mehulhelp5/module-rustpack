#!/bin/sh
# Release builds of the two static (musl) binaries from this source and lock file, in the capped cargo
# container (dev/cargo.sh). Writes <out>/rustpack-x86_64 and <out>/rustpack-aarch64, each with a .sha256.
# usage: dev/release.sh <out-dir>
set -eu
[ $# -eq 1 ] || { echo "usage: dev/release.sh <out-dir>" >&2; exit 2; }
here=$(cd "$(dirname "$0")" && pwd)
out=$1
mkdir -p "$out"
out=$(cd "$out" && pwd)
img=rustpack-rs-musl:1.99
docker image inspect "$img" >/dev/null 2>&1 || docker build -q -t "$img" -f "$here/Dockerfile.musl" "$here" >&2
export RUSTPACK_IMAGE=$img
for pair in x86_64:x86_64-unknown-linux-musl aarch64:aarch64-unknown-linux-musl; do
  arch=${pair%%:*}; triple=${pair#*:}
  "$here/cargo.sh" musl build --release --locked --target "$triple" >&2
  cache=${RUSTPACK_RS_CACHE:-$HOME/.cache/rustpack-rs}
  cp "$cache/target-musl/$triple/release/rustpack" "$out/rustpack-$arch"
  (cd "$out" && sha256sum "rustpack-$arch" > "rustpack-$arch.sha256")
done
