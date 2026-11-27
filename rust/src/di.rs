//! `di.xml` of every enabled module (global and the area's), merged: preferences, types and
//! virtual types with their arguments. Used to find what a UI data provider or element class
//! really is, and the classes its arguments name (form modifier pools).

use crate::layout::XmlCache;
use crate::shop::Shop;
use crate::xml::Element;
use std::collections::{BTreeSet, HashMap};

/// The merged DI configuration of one area.
#[derive(Debug, Default)]
pub struct Di {
    preferences: HashMap<String, String>,
    /// Type or virtual type → its `<arguments>` elements, in merge order.
    arguments: HashMap<String, Vec<Element>>,
    /// Virtual type → the type it is made from.
    virtual_types: HashMap<String, String>,
}

fn norm(c: &str) -> String {
    c.trim().trim_start_matches('\\').to_string()
}

impl Di {
    pub fn load(shop: &Shop, area: &str, cache: &mut XmlCache) -> Di {
        let mut files = vec![shop.root.join("app/etc/di.xml")];
        for m in &shop.modules {
            files.push(m.dir.join("etc/di.xml"));
            files.push(m.dir.join("etc").join(area).join("di.xml"));
        }
        let mut di = Di::default();
        for f in files {
            let Some(doc) = cache.get(&f) else { continue };
            for e in &doc.children {
                match e.name.as_str() {
                    "preference" => {
                        if let (Some(a), Some(b)) = (e.attr("for"), e.attr("type")) {
                            di.preferences.insert(norm(a), norm(b));
                        }
                    }
                    "type" | "virtualType" => {
                        let Some(name) = e.attr("name").map(norm) else { continue };
                        if e.name == "virtualType"
                            && let Some(t) = e.attr("type")
                        {
                            di.virtual_types.insert(name.clone(), norm(t));
                        }
                        for a in e.children_named("arguments") {
                            di.arguments.entry(name.clone()).or_default().push(a.clone());
                        }
                    }
                    _ => {}
                }
            }
        }
        di
    }

    /// The class PHP finally instantiates for `class` (preference, then virtual type chain).
    pub fn concrete(&self, class: &str) -> String {
        let mut c = norm(class);
        for _ in 0..16 {
            if let Some(p) = self.preferences.get(&c) {
                c.clone_from(p);
            } else if let Some(t) = self.virtual_types.get(&c) {
                c.clone_from(t);
            } else {
                break;
            }
        }
        c
    }

    /// True when DI knows `class` as a type or virtual type.
    pub fn knows(&self, class: &str) -> bool {
        let c = norm(class);
        self.arguments.contains_key(&c) || self.virtual_types.contains_key(&c) || self.preferences.contains_key(&c)
    }

    /// Every string value in the arguments of `class` (and the types it is made from).
    pub fn argument_strings(&self, class: &str) -> Vec<String> {
        let mut out = Vec::new();
        let mut c = norm(class);
        for _ in 0..16 {
            if let Some(args) = self.arguments.get(&c) {
                for a in args {
                    a.walk(&mut |e| {
                        if e.attr("xsi:type") == Some("string") && !e.text().is_empty() {
                            out.push(e.text().to_string());
                        }
                    });
                }
            }
            match self.virtual_types.get(&c).or_else(|| self.preferences.get(&c)) {
                Some(n) => c.clone_from(n),
                None => break,
            }
        }
        out
    }

    /// The value of argument `name` of every DI type whose name ends with `suffix`.
    pub fn named_arguments(&self, suffix: &str, name: &str) -> Vec<String> {
        let mut out = Vec::new();
        let mut types: Vec<&String> = self.arguments.keys().filter(|t| t.ends_with(suffix)).collect();
        types.sort();
        for t in types {
            for a in &self.arguments[t] {
                for arg in a.children_named("argument") {
                    if arg.attr("name") == Some(name) && !arg.text().is_empty() {
                        out.push(arg.text().to_string());
                    }
                }
            }
        }
        out
    }

    /// Class names in the arguments of `class` and of every type it is made from:
    /// `xsi:type="object"` values and string items that name a class.
    pub fn argument_classes(&self, class: &str, is_class: &dyn Fn(&str) -> bool) -> BTreeSet<String> {
        let mut out = BTreeSet::new();
        let mut c = norm(class);
        for _ in 0..16 {
            if let Some(args) = self.arguments.get(&c) {
                for a in args {
                    a.walk(&mut |e| {
                        let t = e.text();
                        if t.is_empty() {
                            return;
                        }
                        let typ = e.attr("xsi:type").unwrap_or("");
                        if typ == "object" || (typ == "string" && t.contains('\\') && is_class(t)) {
                            out.insert(norm(t));
                        }
                    });
                }
            }
            match self.virtual_types.get(&c).or_else(|| self.preferences.get(&c)) {
                Some(n) => c.clone_from(n),
                None => break,
            }
        }
        out
    }
}
