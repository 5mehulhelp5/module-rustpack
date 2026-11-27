//! Build flags of the loading additions, all on by default; off for a shop in `app/etc/config.php`
//! (`system/default/rustpack/build/<flag>` = `0`, a file the binary already reads) or for one run with
//! `--feature <flag>=off`. The manifest records what a build used.

use crate::error::Error;
use serde::{Deserialize, Serialize};
use std::path::Path;

/// What a build adds on top of the plain bundles.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[allow(clippy::struct_excessive_bools)]
pub struct Features {
    /// `text!` templates a bundle's modules name go into that bundle.
    pub template_pack: bool,
    /// UMD and self-naming libraries, files of helper declarations then one `define`, and the
    /// child components named in JS `defaults` (`component: '…'`).
    pub shapes: bool,
    /// The page preloads its bundles; the core bundle carries the V8 compile hint.
    pub preload: bool,
    /// A per-deploy index file for the browser's idle prefetch of the next deploy's bundles.
    pub idle_prefetch: bool,
}

impl Default for Features {
    fn default() -> Features {
        Features { template_pack: true, shapes: true, preload: true, idle_prefetch: true }
    }
}

const NAMES: [&str; 4] = ["template_pack", "shapes", "preload", "idle_prefetch"];

impl Features {
    fn set(&mut self, name: &str, on: bool) -> bool {
        match name {
            "template_pack" => self.template_pack = on,
            "shapes" => self.shapes = on,
            "preload" => self.preload = on,
            "idle_prefetch" => self.idle_prefetch = on,
            _ => return false,
        }
        true
    }

    /// The flags for the release at `root`: defaults, then `config.php`, then `overrides`
    /// (`<flag>=on|off`).
    pub fn load(root: &Path, overrides: &[String]) -> Result<Features, Error> {
        let p = root.join("app/etc/config.php");
        let src = std::fs::read_to_string(&p).map_err(|e| Error::input(&p, e))?;
        let mut f = Features::default();
        if let Some(build) = php_array(&src).as_ref().and_then(|v| v.get(&["system", "default", "rustpack", "build"])) {
            for name in NAMES {
                if let Some(v) = build.get(&[name]) {
                    f.set(name, v.flag(&format!("app/etc/config.php system/default/rustpack/build/{name}"))?);
                }
            }
        }
        for o in overrides {
            let (name, v) = o.split_once('=').ok_or_else(|| Error::Usage(format!("--feature {o}: expected <flag>=on|off")))?;
            let on = match v {
                "on" | "1" => true,
                "off" | "0" => false,
                _ => return Err(Error::Usage(format!("--feature {o}: value must be on or off"))),
            };
            if !f.set(name, on) {
                return Err(Error::Usage(format!("--feature {o}: unknown flag (known: {})", NAMES.join(", "))));
            }
        }
        Ok(f)
    }
}

/// A PHP literal value as `config.php` writes it.
#[derive(Debug, Clone, PartialEq)]
pub enum Php {
    Scalar(String),
    Array(Vec<(String, Php)>),
}

impl Php {
    /// The value at `keys` below this array.
    pub fn get(&self, keys: &[&str]) -> Option<&Php> {
        let mut cur = self;
        for k in keys {
            let Php::Array(items) = cur else { return None };
            cur = &items.iter().rev().find(|(key, _)| key == k)?.1;
        }
        Some(cur)
    }

    /// `'1'`, `1`, `true` → on; `'0'`, `0`, `false`, `''`, `null` → off; anything else is a usage
    /// error naming `key`.
    pub fn flag(&self, key: &str) -> Result<bool, Error> {
        match self {
            Php::Scalar(s) => match s.to_ascii_lowercase().as_str() {
                "1" | "true" => Ok(true),
                "0" | "false" | "" | "null" => Ok(false),
                _ => Err(Error::Usage(format!("{key}: value '{s}' is not 0 or 1"))),
            },
            Php::Array(_) => Err(Error::Usage(format!("{key}: an array is not 0 or 1"))),
        }
    }
}

#[derive(Debug, PartialEq)]
enum Tok {
    Str(String),
    Word(String),
    Arrow,
    Open,
    Close,
    Comma,
}

fn tokens(src: &str) -> Vec<Tok> {
    let b = src.as_bytes();
    let mut out = Vec::new();
    let mut i = 0;
    while i < b.len() {
        let c = b[i];
        match c {
            b'\'' | b'"' => {
                let mut s = Vec::new();
                i += 1;
                while i < b.len() && b[i] != c {
                    if b[i] == b'\\' && i + 1 < b.len() {
                        i += 1;
                    }
                    s.push(b[i]);
                    i += 1;
                }
                out.push(Tok::Str(String::from_utf8_lossy(&s).into_owned()));
                i += 1;
            }
            b'/' if b.get(i + 1) == Some(&b'/') => {
                while i < b.len() && b[i] != b'\n' {
                    i += 1;
                }
            }
            b'#' => {
                while i < b.len() && b[i] != b'\n' {
                    i += 1;
                }
            }
            b'/' if b.get(i + 1) == Some(&b'*') => {
                i += 2;
                while i + 1 < b.len() && !(b[i] == b'*' && b[i + 1] == b'/') {
                    i += 1;
                }
                i += 2;
            }
            b'=' if b.get(i + 1) == Some(&b'>') => {
                out.push(Tok::Arrow);
                i += 2;
            }
            b'[' | b'(' => {
                out.push(Tok::Open);
                i += 1;
            }
            b']' | b')' => {
                out.push(Tok::Close);
                i += 1;
            }
            b',' => {
                out.push(Tok::Comma);
                i += 1;
            }
            _ if c.is_ascii_alphanumeric() || c == b'_' || c == b'-' || c == b'.' => {
                let s = i;
                while i < b.len() && (b[i].is_ascii_alphanumeric() || b[i] == b'_' || b[i] == b'-' || b[i] == b'.') {
                    i += 1;
                }
                out.push(Tok::Word(src[s..i].to_string()));
            }
            _ => i += 1,
        }
    }
    out
}

fn value(t: &[Tok], i: &mut usize) -> Option<Php> {
    match t.get(*i)? {
        Tok::Str(s) | Tok::Word(s) if !s.eq_ignore_ascii_case("array") => {
            *i += 1;
            Some(Php::Scalar(s.clone()))
        }
        Tok::Word(_) => {
            *i += 1;
            value(t, i)
        }
        Tok::Open => {
            *i += 1;
            let mut items = Vec::new();
            let mut next = 0usize;
            loop {
                match t.get(*i)? {
                    Tok::Close => {
                        *i += 1;
                        return Some(Php::Array(items));
                    }
                    Tok::Comma => *i += 1,
                    _ => {
                        let first = value(t, i)?;
                        if t.get(*i) == Some(&Tok::Arrow) {
                            *i += 1;
                            let v = value(t, i)?;
                            let Php::Scalar(k) = first else { return None };
                            items.push((k, v));
                        } else {
                            items.push((next.to_string(), first));
                            next += 1;
                        }
                    }
                }
            }
        }
        _ => None,
    }
}

/// The array `config.php` returns (`return [ … ];`), or `None` when it cannot be read.
pub fn php_array(src: &str) -> Option<Php> {
    let t = tokens(src);
    let mut i = t.iter().position(|k| *k == Tok::Word("return".into()))? + 1;
    value(&t, &mut i)
}

#[cfg(test)]
#[allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]
mod tests;
