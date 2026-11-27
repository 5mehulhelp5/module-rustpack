use super::*;

/// A deployed theme/locale folder in a fresh temp dir.
pub(crate) fn fixture(name: &str, files: &[(&str, &str)]) -> PathBuf {
    let dir = std::env::temp_dir().join(format!("rustpack-test-{name}-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&dir);
    for (rel, body) in files {
        let p = dir.join(rel);
        std::fs::create_dir_all(p.parent().unwrap()).unwrap();
        std::fs::write(p, body).unwrap();
    }
    dir
}

const CONFIG: &str = "(function(require){(function(){var config={map:{'*':{'alias':'Mod/js/real'}},\
paths:{'jquery/ui':'jquery/jquery-ui','cdn':'https://cdn.test/x'},shim:{'legacy':['jquery']},\
config:{mixins:{'Mod/js/target':{'Mod/js/target-mixin':true}}},bundles:{'other':['Mod/js/inother']},deps:['Mod/js/global']};\
require.config(config);})();})(require);";

fn graph(name: &str) -> (PathBuf, Graph) {
    let d = fixture(
        name,
        &[
            ("requirejs-config.min.js", CONFIG),
            ("requirejs-min-resolver.min.js", ""),
            ("Mod/js/page.min.js", "define(['alias','./target','legacy','text!Mod/t.html','jquery/ui','Mod/js/umd','cdn/lib','Mod/js/inother'],function(){});"),
            ("Mod/js/real.min.js", "define(['jquery'],function(){});"),
            ("Mod/js/target.min.js", "define([],function(){});"),
            ("Mod/js/target-mixin.min.js", "define(['Mod/js/mixdep'],function(){});"),
            ("Mod/js/mixdep.min.js", "define([],function(){});"),
            ("Mod/js/inother.min.js", "define([],function(){});"),
            ("Mod/js/global.min.js", "'use strict';define([],function(){});"),
            ("Mod/js/umd.min.js", "(function(f){if(typeof define==='function'&&define.amd){define(['Mod/js/mixdep'],f);}else{f();}})(function(){});"),
            ("legacy.min.js", "window.Legacy=1;"),
            ("jquery.min.js", "define('jquery',[],function(){});"),
            ("jquery/jquery-ui.min.js", "define(['jquery'],function(){});"),
            ("text.min.js", "define([],function(){});"),
            ("js/bundle/bundle0.min.js", "define('x',[],function(){});"),
        ],
    );
    let g = Graph::load(&d, 2).unwrap();
    (d, g)
}

#[test]
fn spec_exclusions() {
    let (d, g) = graph("excl");
    let c = g.closure([&"Mod/js/page".to_string()]);
    assert_eq!(c["Mod/js/page"], Status::Bundle("Mod/js/page.min.js".into()));
    assert_eq!(c["Mod/js/real"], Status::Bundle("Mod/js/real.min.js".into()), "map applied");
    assert_eq!(c["Mod/js/target"], Status::Excluded(Exclusion::MixinTarget));
    assert_eq!(c["Mod/js/target-mixin"], Status::Bundle("Mod/js/target-mixin.min.js".into()), "mixins of a reached target are reached");
    assert_eq!(c["Mod/js/mixdep"], Status::Bundle("Mod/js/mixdep.min.js".into()));
    assert_eq!(c["legacy"], Status::Excluded(Exclusion::Shim));
    assert_eq!(c["jquery"], Status::Excluded(Exclusion::Named), "reached through the shim");
    assert_eq!(c["text!Mod/t.html"], Status::Excluded(Exclusion::Plugin));
    assert_eq!(c["text"], Status::Bundle("text.min.js".into()), "the plugin module itself");
    assert_eq!(c["jquery/ui"], Status::Excluded(Exclusion::PathsKey));
    assert_eq!(c["Mod/js/umd"], Status::Excluded(Exclusion::NotSingleDefine));
    assert_eq!(c["cdn/lib"], Status::Excluded(Exclusion::Url));
    assert_eq!(c["Mod/js/inother"], Status::Excluded(Exclusion::BundlesEntry));
    assert_eq!(g.status("js/bundle/bundle0"), Status::Excluded(Exclusion::JsBundle));
    assert_eq!(g.status("Mod/js/nothere"), Status::Missing);
    assert_eq!(g.deps, vec!["Mod/js/global"]);
    let _ = std::fs::remove_dir_all(d);
}

#[test]
fn a_template_listed_under_bundles_is_not_packed() {
    let d = fixture(
        "tplbundles",
        &[
            ("requirejs-config.min.js", "require.config({paths:{'text':'mage/requirejs/text'},bundles:{'other':['text!Mod/template/a.html']}});"),
            ("requirejs-min-resolver.min.js", ""),
            ("mage/requirejs/text.min.js", "define([],function(){});"),
            ("Mod/template/a.html", "<a/>"),
            ("Mod/template/b.html", "<b/>"),
        ],
    );
    let mut g = Graph::load(&d, 1).unwrap();
    g.templates = true;
    assert_eq!(g.status("text!Mod/template/a.html"), Status::Excluded(Exclusion::Plugin));
    assert_eq!(g.status("text!Mod/template/b.html"), Status::Bundle("Mod/template/b.html".into()));
    let _ = std::fs::remove_dir_all(d);
}

#[cfg(unix)]
#[test]
fn files_outside_the_folder_by_real_path() {
    let (d, g) = graph("outside");
    let other = d.with_extension("elsewhere");
    std::fs::create_dir_all(&other).unwrap();
    std::fs::write(other.join("x.min.js"), "define([],function(){});").unwrap();
    std::os::unix::fs::symlink(other.join("x.min.js"), d.join("Mod/js/linked.min.js")).unwrap();
    let g2 = Graph::load(&d, 1).unwrap();
    assert_eq!(g2.status("Mod/js/linked"), Status::Excluded(Exclusion::Outside));
    drop(g);
    let _ = std::fs::remove_dir_all(d);
    let _ = std::fs::remove_dir_all(other);
}

#[test]
fn remembered_answers_follow_the_feature_flags() {
    let (d, mut g) = graph("memo");
    let first = g.closure([&"Mod/js/page".to_string()]);
    assert_eq!(g.closure([&"Mod/js/page".to_string()]), first, "asked twice, answered the same");
    assert_eq!(g.status("Mod/js/umd"), Status::Excluded(Exclusion::NotSingleDefine));
    assert_eq!(g.status("jquery"), Status::Excluded(Exclusion::Named));
    g.shapes = true;
    assert_eq!(g.status("Mod/js/umd"), Status::Bundle("Mod/js/umd.min.js".into()), "a flag set later is not answered from before");
    assert!(g.edges("Mod/js/page").contains(&"Mod/js/real".to_string()));
    g.shapes = false;
    assert_eq!(g.status("Mod/js/umd"), Status::Excluded(Exclusion::NotSingleDefine));
    assert_eq!(g.closure([&"Mod/js/page".to_string()]), first);
    assert_eq!(g.content_sha("Mod/js/real.min.js"), Some(crate::bundle::sha256(b"define(['jquery'],function(){});")));
    assert_eq!(g.content_sha("Mod/js/nothere.min.js"), None);
    let _ = std::fs::remove_dir_all(d);
}
