//! Page Builder `content_type/*.xml`: what the stage configuration printed with the editor names
//! (type `component`, mass converters, `<additional_data>` strings, element types and providers).
//! Preview components, appearance templates, readers and converters load when the stage renders
//! saved content; with feature `shapes` they are roots too (`stage`).

use crate::layout::XmlCache;
use crate::shop::Shop;
use std::collections::{BTreeMap, BTreeSet};

/// What one content type contributes.
#[derive(Debug, Default, Clone)]
pub struct TypeRoots {
    pub component: Option<String>,
    pub strings: BTreeSet<String>,
    /// `componentType` / `formElement` values (UI definitions).
    pub elements: BTreeSet<String>,
    /// `xsi:type="object"` provider classes.
    pub classes: BTreeSet<String>,
    /// Every attribute value of the type's elements (what the stage loads when it renders).
    pub stage: BTreeSet<String>,
}

/// Content types by name (later modules replace a type's `component`).
#[derive(Debug, Default)]
pub struct PageBuilder {
    pub types: BTreeMap<String, TypeRoots>,
}

impl PageBuilder {
    pub fn load(shop: &Shop, area: &str, cache: &mut XmlCache) -> PageBuilder {
        let mut pb = PageBuilder::default();
        for m in &shop.modules {
            let dir = m.dir.join("view").join(area).join("pagebuilder/content_type");
            let Ok(rd) = std::fs::read_dir(&dir) else { continue };
            let mut files: Vec<_> = rd.filter_map(Result::ok).map(|e| e.path()).filter(|p| p.extension().is_some_and(|x| x == "xml")).collect();
            files.sort();
            for f in files {
                let Some(doc) = cache.get(&f) else { continue };
                for t in doc.children_named("type") {
                    let Some(name) = t.attr("name") else { continue };
                    let entry = pb.types.entry(name.to_string()).or_default();
                    if let Some(c) = t.attr("component") {
                        entry.component = Some(c.to_string());
                    }
                    t.walk(&mut |e| {
                        if e.name == "converter"
                            && let Some(c) = e.attr("component")
                        {
                            entry.strings.insert(c.to_string());
                        }
                        // the stage renders saved content at once: preview and master components,
                        // appearance templates, element readers and converters (feature `shapes`
                        // made most of these files bundleable; the scanner keeps only real ids)
                        for (k, v) in &e.attrs {
                            if k != "name" && !v.is_empty() {
                                entry.stage.insert(v.clone());
                            }
                        }
                    });
                    for ad in t.children_named("additional_data") {
                        ad.walk(&mut |e| {
                            let v = e.text();
                            if v.is_empty() {
                                return;
                            }
                            match (e.attr("xsi:type"), e.attr("name")) {
                                (Some("object"), _) => {
                                    entry.classes.insert(v.to_string());
                                }
                                (_, Some("componentType" | "formElement")) => {
                                    entry.elements.insert(v.to_string());
                                }
                                _ => {
                                    entry.strings.insert(v.to_string());
                                }
                            }
                        });
                    }
                }
            }
        }
        pb
    }

    /// All content types merged into one set.
    pub fn all(&self) -> TypeRoots {
        let mut r = TypeRoots::default();
        for t in self.types.values() {
            r.strings.extend(t.component.iter().cloned());
            r.strings.extend(t.strings.iter().cloned());
            r.elements.extend(t.elements.iter().cloned());
            r.classes.extend(t.classes.iter().cloned());
            r.stage.extend(t.stage.iter().cloned());
        }
        r
    }
}
