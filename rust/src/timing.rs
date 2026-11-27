//! Where the time of a build goes: one counter per kind of work, added up over every thread, and
//! printed as one line at the end of `rustpack build`. A phase that runs on several threads can
//! therefore show more seconds than the build took.

use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Instant;

/// The kinds of work a build is made of.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Phase {
    /// Module and theme registry, listing the deployed files.
    Discover,
    /// Reading deployed JS files and templates.
    Read,
    /// Parsing JS files (the first analysis of each file).
    Parse,
    /// Layout, DI, UI component and PHP reading: from page handles to root ids.
    Scan,
    /// Dependency closures of core and of every page handle.
    Graph,
    /// Putting bundle texts together, with the second look at each source.
    Render,
    /// Parsing each finished bundle and comparing its defines.
    Check,
    /// sha256 of bundles and of files read back.
    Hash,
    /// Brotli: compressing, and testing earlier `.br` files for reuse.
    Compress,
    /// Writing and linking the output files.
    Write,
    /// Reading the written folder back against its manifest.
    Verify,
    /// Carry-forward from the previous release.
    Carry,
    /// Linking equal files of the area.
    Dedupe,
}

const ALL: [(Phase, &str); 13] = [
    (Phase::Discover, "discover"),
    (Phase::Read, "read"),
    (Phase::Parse, "parse"),
    (Phase::Scan, "scan"),
    (Phase::Graph, "graph"),
    (Phase::Render, "render"),
    (Phase::Check, "check"),
    (Phase::Hash, "hash"),
    (Phase::Compress, "brotli"),
    (Phase::Write, "write"),
    (Phase::Verify, "verify"),
    (Phase::Carry, "carry"),
    (Phase::Dedupe, "dedupe"),
];

static NANOS: [AtomicU64; ALL.len()] = [const { AtomicU64::new(0) }; ALL.len()];

/// Adds its lifetime to one phase when dropped.
pub struct Span(Phase, Instant);

/// Starts measuring `phase`; spans of different phases must not be nested.
pub fn span(phase: Phase) -> Span {
    Span(phase, Instant::now())
}

impl Drop for Span {
    fn drop(&mut self) {
        let nanos = u64::try_from(self.1.elapsed().as_nanos()).unwrap_or(u64::MAX);
        NANOS[self.0 as usize].fetch_add(nanos, Ordering::Relaxed);
    }
}

/// Runs `f` inside a span of `phase`.
pub fn time<T>(phase: Phase, f: impl FnOnce() -> T) -> T {
    let _s = span(phase);
    f()
}

/// `discover 0.1s, read 0.4s, …`: every phase, in a fixed order.
pub fn line() -> String {
    ALL.iter()
        .map(|(p, name)| {
            let nanos = NANOS[*p as usize].load(Ordering::Relaxed);
            format!("{name} {}.{:02}s", nanos / 1_000_000_000, nanos % 1_000_000_000 / 10_000_000)
        })
        .collect::<Vec<_>>()
        .join(", ")
}
