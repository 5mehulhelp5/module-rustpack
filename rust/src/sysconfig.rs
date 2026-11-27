//! Stores > Configuration: every enabled module's `etc/adminhtml/system.xml` and its `<include>`
//! files. Per section id, the `frontend_model` block classes of the section, its groups and its
//! fields: the form renders those blocks, so their templates name the section's JS.

use crate::layout::XmlCache;
use crate::shop::Shop;
use crate::xml::Element;
use std::collections::{BTreeMap, BTreeSet};
use std::path::PathBuf;

/// The one page handle of every configuration section.
pub const HANDLE: &str = "adminhtml_system_config_edit";

/// How deep `<include>` files are followed.
const INCLUDE_DEPTH: u8 = 6;

/// `frontend_model` classes by section id, merged over all modules.
#[derive(Debug, Default)]
pub struct SystemConfig {
    pub sections: BTreeMap<String, BTreeSet<String>>,
}

/// A section id as Magento accepts it in the URL (`section/<id>`).
pub fn plain_section(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'_')
}

impl SystemConfig {
    pub fn load(shop: &Shop, cache: &mut XmlCache) -> SystemConfig {
        let mut s = SystemConfig::default();
        for m in &shop.modules {
            let f = m.dir.join("etc/adminhtml/system.xml");
            let Some(doc) = cache.get(&f).cloned() else { continue };
            for system in doc.children_named("system") {
                for section in system.children_named("section") {
                    let Some(id) = section.attr("id").filter(|i| plain_section(i)) else { continue };
                    let mut found = BTreeSet::new();
                    collect(shop, cache, section, 0, &mut found);
                    s.sections.entry(id.to_string()).or_default().extend(found);
                }
            }
        }
        s
    }
}

/// `etc/adminhtml/<file>` of the module an include path names.
fn include_file(shop: &Shop, path: &str) -> Option<PathBuf> {
    let (module, rel) = path.split_once("::")?;
    if rel.split('/').any(|p| p.is_empty() || p == "..") {
        return None;
    }
    Some(shop.module_dir(module)?.join("etc/adminhtml").join(rel))
}

fn collect(shop: &Shop, cache: &mut XmlCache, e: &Element, depth: u8, out: &mut BTreeSet<String>) {
    for c in &e.children {
        match c.name.as_str() {
            "frontend_model" => {
                let v = c.text().trim_start_matches('\\');
                if !v.is_empty() {
                    out.insert(v.to_string());
                }
            }
            "include" => {
                if depth >= INCLUDE_DEPTH {
                    continue;
                }
                let Some(f) = c.attr("path").and_then(|p| include_file(shop, p)) else { continue };
                let Some(doc) = cache.get(&f).cloned() else { continue };
                collect(shop, cache, &doc, depth + 1, out);
            }
            _ => collect(shop, cache, c, depth, out),
        }
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]
mod tests;
