#!/bin/sh
# Run cargo in a throwaway container with capped CPU/memory so it cannot starve the host.
# usage: dev/cargo.sh <target-dir-name> <cargo args...>; caches in $RUSTPACK_RS_CACHE (~/.cache/rustpack-rs).
# Optional mounts: RUSTPACK_SHOP=<dir> -> /shop (read-only), RUSTPACK_OUT=<dir> -> /out, RUSTPACK_REF=<dir> -> /ref (read-only).
set -eu
T=$1; shift
here=$(cd "$(dirname "$0")/.." && pwd)
C=${RUSTPACK_RS_CACHE:-$HOME/.cache/rustpack-rs}
mkdir -p "$C/cargo-home" "$C/target-$T"
# Toolchain image, built from dev/Dockerfile.dev.
dev_dir="$here/dev"
# RUSTPACK_IMAGE overrides the image; the default is built if missing.
img=${RUSTPACK_IMAGE:-rustpack-rs-dev:1.99}
[ "$img" != rustpack-rs-dev:1.99 ] || docker image inspect rustpack-rs-dev:1.99 >/dev/null 2>&1 || docker build -q -t rustpack-rs-dev:1.99 -f "$dev_dir/Dockerfile.dev" "$dev_dir" >&2
extra=""
[ -n "${RUSTPACK_SHOP:-}" ] && extra="$extra -v $RUSTPACK_SHOP:/shop:ro"
[ -n "${RUSTPACK_OUT:-}" ] && extra="$extra -v $RUSTPACK_OUT:/out"
[ -n "${RUSTPACK_REF:-}" ] && extra="$extra -v $RUSTPACK_REF:/ref:ro"
# shellcheck disable=SC2086
exec docker run --rm --user "$(id -u):$(id -g)" --cpus=2 --memory=3g --label rustpack-rs-build=1 \
  -e CARGO_HOME=/cargo -e CARGO_TARGET_DIR=/target -e HOME=/tmp -e TMPDIR=/var/tmp \
  -e CARGO_TARGET_AARCH64_UNKNOWN_LINUX_GNU_LINKER=aarch64-linux-gnu-gcc \
  -v "$C/cargo-home:/cargo" -v "$C/target-$T:/target" -v "$here:/src" $extra -w /src \
  "$img" cargo "$@"
