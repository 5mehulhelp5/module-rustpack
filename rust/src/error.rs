//! The one error type of a run. Each kind has its own exit code, so the Magento module can tell a
//! wrong call from unreadable shop input from a failed build check.

use std::fmt;

/// Why a command ended with a non-zero status.
#[derive(Debug)]
pub enum Error {
    /// The command line or its arguments are wrong (exit 2).
    Usage(String),
    /// A shop file that must exist is missing or cannot be parsed (exit 3).
    Input(String),
    /// A build check failed; nothing was written for that theme and locale (exit 4).
    Check(String),
    /// Writing the output failed (exit 5).
    Io(String),
    /// Coverage against a reference set is below the bar (exit 6).
    Coverage(String),
}

impl Error {
    /// The process status for this error kind.
    pub fn exit_code(&self) -> u8 {
        match self {
            Error::Usage(_) => 2,
            Error::Input(_) => 3,
            Error::Check(_) => 4,
            Error::Io(_) => 5,
            Error::Coverage(_) => 6,
        }
    }

    /// An unreadable input file, with its path.
    pub fn input(path: &std::path::Path, e: impl fmt::Display) -> Error {
        Error::Input(format!("{}: {e}", path.display()))
    }

    /// A failed write, with its path.
    pub fn io(path: &std::path::Path, e: impl fmt::Display) -> Error {
        Error::Io(format!("{}: {e}", path.display()))
    }
}

impl fmt::Display for Error {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let (kind, msg) = match self {
            Error::Usage(m) => ("usage", m),
            Error::Input(m) => ("input", m),
            Error::Check(m) => ("build check", m),
            Error::Io(m) => ("write", m),
            Error::Coverage(m) => ("coverage", m),
        };
        write!(f, "{kind}: {msg}")
    }
}
