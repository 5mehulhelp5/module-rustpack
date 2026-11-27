pub(crate) mod build;
pub(crate) mod coverage;
pub(crate) mod status;

use crate::cli::Target;
use std::path::PathBuf;

/// Where `rustpack/` of one locale lives.
pub fn locale_out(t: &Target, locale: &str) -> PathBuf {
    match &t.out {
        Some(o) => o.join(&t.area).join(&t.theme).join(locale),
        None => crate::analysis::static_theme_dir(&t.root, &t.area, &t.theme).join(locale),
    }
}
