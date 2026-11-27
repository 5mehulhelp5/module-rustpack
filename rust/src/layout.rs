//! Layout XML per handle, merged as Magento collects it: module `view/base` and `view/<area>` files
//! in module order, then the theme chain (parent first) with its `override/base` and
//! `override/theme` replacements; `<update handle>` includes are resolved recursively.

use crate::shop::{Shop, read_opt};
use crate::xml::{self, Element};
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::path::{Path, PathBuf};

/// Where one layout file came from, for the override rules.
#[derive(Debug, Clone, PartialEq, Eq)]
enum Origin {
    Module(String),
    /// (theme, module folder in the theme)
    Theme(String, String),
}

/// All layout files of one kind (`layout` or `page_layout`) by handle, in merge order.
#[derive(Debug, Default)]
pub struct LayoutIndex {
    files: BTreeMap<String, Vec<PathBuf>>,
}

fn xml_files(dir: &Path) -> Vec<(String, PathBuf)> {
    let mut v: Vec<(String, PathBuf)> = std::fs::read_dir(dir)
        .map(|rd| {
            rd.filter_map(Result::ok)
                .map(|e| e.path())
                .filter(|p| p.extension().is_some_and(|x| x == "xml") && p.is_file())
                .filter_map(|p| p.file_stem().map(|s| (s.to_string_lossy().into_owned(), p.clone())))
                .collect()
        })
        .unwrap_or_default();
    v.sort();
    v
}

impl LayoutIndex {
    /// Indexes `kind` (`layout` or `page_layout`) for `area` and the theme chain (parent first).
    pub fn build(shop: &Shop, area: &str, chain: &[(String, PathBuf)], kind: &str) -> LayoutIndex {
        let mut entries: BTreeMap<String, Vec<(Origin, PathBuf)>> = BTreeMap::new();
        for m in &shop.modules {
            for sub in ["base", area] {
                for (h, p) in xml_files(&m.dir.join("view").join(sub).join(kind)) {
                    entries.entry(h).or_default().push((Origin::Module(m.name.clone()), p));
                }
            }
        }
        for (theme, tdir) in chain {
            for m in &shop.modules {
                let mdir = tdir.join(&m.name).join(kind);
                for (h, p) in xml_files(&mdir.join("override/base")) {
                    let list = entries.entry(h).or_default();
                    list.retain(|(o, _)| o != &Origin::Module(m.name.clone()));
                    list.push((Origin::Module(m.name.clone()), p));
                }
                for (vendor_theme, _) in chain {
                    for (h, p) in xml_files(&mdir.join("override/theme").join(vendor_theme)) {
                        let list = entries.entry(h).or_default();
                        let replaced = Origin::Theme(vendor_theme.clone(), m.name.clone());
                        list.retain(|(o, _)| o != &replaced);
                        list.push((replaced, p));
                    }
                }
                for (h, p) in xml_files(&mdir) {
                    entries.entry(h).or_default().push((Origin::Theme(theme.clone(), m.name.clone()), p));
                }
            }
        }
        LayoutIndex { files: entries.into_iter().map(|(h, v)| (h, v.into_iter().map(|(_, p)| p).collect())).collect() }
    }

    /// Handles that have at least one file.
    pub fn handles(&self) -> impl Iterator<Item = &String> {
        self.files.keys()
    }

    /// The files of one handle in merge order.
    pub fn files(&self, handle: &str) -> &[PathBuf] {
        self.files.get(handle).map_or(&[], Vec::as_slice)
    }
}

/// Parsed layout files, cached by path.
#[derive(Debug, Default)]
pub struct XmlCache {
    docs: HashMap<PathBuf, Option<Element>>,
    pub errors: BTreeSet<String>,
}

impl XmlCache {
    pub fn get(&mut self, path: &Path) -> Option<&Element> {
        if !self.docs.contains_key(path) {
            let el = read_opt(path).and_then(|s| match xml::parse(&s) {
                Ok(e) => Some(e),
                Err(e) => {
                    self.errors.insert(format!("{}: {e}", path.display()));
                    None
                }
            });
            self.docs.insert(path.to_path_buf(), el);
        }
        self.docs.get(path).and_then(Option::as_ref)
    }
}

/// `handle` and every handle it includes through `<update handle>`, depth first, each once.
pub fn handle_closure(index: &LayoutIndex, cache: &mut XmlCache, handle: &str) -> Vec<String> {
    let mut out = Vec::new();
    let mut stack = vec![handle.to_string()];
    let mut seen = BTreeSet::new();
    while let Some(h) = stack.pop() {
        if !seen.insert(h.clone()) {
            continue;
        }
        let mut updates = Vec::new();
        for f in index.files(&h) {
            if let Some(doc) = cache.get(f) {
                doc.walk(&mut |e| {
                    if e.name == "update"
                        && let Some(u) = e.attr("handle")
                    {
                        updates.push(u.to_string());
                    }
                });
            }
        }
        out.push(h);
        for u in updates.into_iter().rev() {
            stack.push(u);
        }
    }
    out
}

/// A block as the merged layout leaves it.
#[derive(Debug, Default, Clone)]
pub struct Block {
    pub class: Option<String>,
    pub template: Option<String>,
    pub removed: bool,
}

/// What the files of a set of handles declare.
#[derive(Debug, Default)]
pub struct Declared {
    /// Blocks by name (unnamed blocks get a generated name).
    pub blocks: BTreeMap<String, Block>,
    pub ui_components: BTreeSet<String>,
    /// Every attribute value and text token, for the id and class checks.
    pub tokens: BTreeSet<String>,
    pub page_layouts: BTreeSet<String>,
    /// `src` of every head asset element (`<script>`, `<link>`, `<css>`).
    pub head_assets: BTreeSet<String>,
    /// `src` of every `<remove src>`.
    pub head_removed: BTreeSet<String>,
}

fn template_argument(e: &Element) -> Option<String> {
    for c in &e.children {
        if c.name == "arguments" {
            for a in c.children_named("argument") {
                if a.attr("name") == Some("template") && !a.text().is_empty() {
                    return Some(a.text().to_string());
                }
            }
        }
        if c.name == "action" && c.attr("method") == Some("setTemplate") {
            for a in c.children_named("argument") {
                if !a.text().is_empty() {
                    return Some(a.text().to_string());
                }
            }
        }
    }
    None
}

impl Declared {
    /// Collects the declarations of `files`, in order (later files win).
    pub fn collect(&mut self, cache: &mut XmlCache, files: &[PathBuf]) {
        for f in files {
            let Some(doc) = cache.get(f) else { continue };
            if let Some(l) = doc.attr("layout") {
                self.page_layouts.insert(l.to_string());
            }
            let mut unnamed = 0usize;
            let file_key = f.display().to_string();
            doc.walk(&mut |e| {
                for (k, v) in &e.attrs {
                    if k != "name" {
                        self.tokens.insert(v.clone());
                    }
                }
                if !e.text().is_empty() {
                    self.tokens.insert(e.text().to_string());
                }
                match e.name.as_str() {
                    "block" => {
                        let name = e.attr("name").map_or_else(
                            || {
                                unnamed += 1;
                                format!("{file_key}#{unnamed}")
                            },
                            str::to_string,
                        );
                        let b = self.blocks.entry(name).or_default();
                        if let Some(c) = e.attr("class") {
                            b.class = Some(c.to_string());
                        }
                        if let Some(t) = e.attr("template").map(str::to_string).or_else(|| template_argument(e)) {
                            b.template = Some(t);
                        }
                        if e.attr("remove") == Some("true") {
                            b.removed = true;
                        }
                    }
                    "referenceBlock" => {
                        if let Some(name) = e.attr("name") {
                            let b = self.blocks.entry(name.to_string()).or_default();
                            if let Some(t) = e.attr("template").map(str::to_string).or_else(|| template_argument(e)) {
                                b.template = Some(t);
                            }
                            if let Some(c) = e.attr("class") {
                                b.class = Some(c.to_string());
                            }
                            match e.attr("remove") {
                                Some("true") => b.removed = true,
                                Some("false") => b.removed = false,
                                _ => {}
                            }
                        }
                    }
                    "remove" => {
                        if let Some(name) = e.attr("name") {
                            self.blocks.entry(name.to_string()).or_default().removed = true;
                        }
                        if let Some(src) = e.attr("src") {
                            self.head_removed.insert(src.to_string());
                        }
                    }
                    "script" | "link" | "css" => {
                        if let Some(src) = e.attr("src") {
                            self.head_assets.insert(src.to_string());
                        }
                    }
                    "uiComponent" => {
                        if let Some(n) = e.attr("name") {
                            self.ui_components.insert(n.to_string());
                        }
                    }
                    _ => {}
                }
            });
        }
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]
mod tests;
