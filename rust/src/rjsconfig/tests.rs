use super::*;

const SRC: &str = "(function(require){(function(){var config={map:{'*':{'ko':'knockoutjs/knockout','a':'x/a'}},paths:{'jquery/ui':'jquery/jquery-ui',fb:['f/one','f/two']},shim:{'legacy':['prototype'],'b':{deps:['c'],exports:'B'}},deps:['js/theme'],config:{mixins:{'t/x':{'m/one':true,'m/off':true}}}};require.config(config);})();\
(function(){var config={map:{'*':{'a':'y/a'}},config:{mixins:{'t/x':{'m/off':false}}},bundles:{'bnd':['p','q']}};require.config(config);})();\
(function(){require(['top/level']);require.config({deps:['inline/dep'],waitSeconds:!1});})();})(require);";

#[test]
fn merges_like_requirejs() {
    let c = RjsConfig::parse(SRC).unwrap();
    assert_eq!(c.calls, 3);
    assert_eq!(c.map["*"]["ko"], "knockoutjs/knockout");
    assert_eq!(c.map["*"]["a"], "y/a", "later map entries win");
    assert_eq!(c.paths["fb"], "f/one");
    assert_eq!(c.shim["legacy"], vec!["prototype"]);
    assert_eq!(c.shim["b"], vec!["c"]);
    assert_eq!(c.mixins["t/x"], vec!["m/one"], "a later false switches a mixin off");
    assert_eq!(c.deps, vec!["js/theme", "top/level", "inline/dep"]);
    assert!(c.bundle_ids().contains("bnd") && c.bundle_ids().contains("q"));
}

#[test]
fn rejects_broken_js() {
    assert!(RjsConfig::parse("(function(){var config={").is_err());
}

/// The assignment form inside a branch, as extensions write it for pages of their own.
const BRANCH: &str = "(function(){var config={config:{mixins:{'t/plain':{'m/plain':true}}},paths:{'lib/a':'lib/a-1'},deps:['d/always']};\
if(window.isSomePage){config.config={mixins:{'t/branch':{'m/branch':true},'t/plain':{'m/plain':false}}};config.deps.push('d/pushed','d/two');\
config.map={'*':{'alias':'real/id'}};config.map['*']['other']='real/other';config.paths['lib/b']='lib/b-2';config['shim']={'old':['d/always']};}\
require.config(config);})();";

#[test]
fn a_branch_counts_as_possible() {
    let c = RjsConfig::parse(BRANCH).unwrap();
    assert_eq!(c.calls, 1);
    assert_eq!(c.mixins["t/branch"], vec!["m/branch"], "a mixin target set by assignment in a branch is a mixin target");
    assert_eq!(c.mixins["t/plain"], vec!["m/plain"], "the branch replaces config.config only on its own pages: the mixin stays possible");
    assert_eq!(c.deps, vec!["d/always", "d/pushed", "d/two"], "deps.push adds");
    assert_eq!(c.map["*"]["alias"], "real/id");
    assert_eq!(c.map["*"]["other"], "real/other", "computed member assignment");
    assert_eq!(c.paths["lib/a"], "lib/a-1");
    assert_eq!(c.paths["lib/b"], "lib/b-2");
    assert_eq!(c.branch_paths.iter().collect::<Vec<_>>(), vec!["lib/b"], "only the paths entry the branch sets");
    assert_eq!(c.shim["old"], vec!["d/always"]);
}

#[test]
fn every_kind_of_branch_is_read() {
    let src = "(function(){var config={};window.a&&(config.config={mixins:{'t/and':{'m/and':true}}});\
window.b?config.paths={'p/yes':'p/one'}:config.paths={'p/no':'p/two'};\
try{config.bundles={'b/x':['b/in']};}catch(e){config.deps=['d/catch'];}\
if(window.c){require.config({config:{mixins:{'t/call':{'m/call':true}}},paths:{'p/call':'p/three'}});}else{var config={deps:['d/else']};}\
require.config(config);})();";
    let c = RjsConfig::parse(src).unwrap();
    assert_eq!(c.calls, 2);
    for t in ["t/and", "t/call"] {
        assert!(c.mixins.contains_key(t), "{t}");
    }
    assert_eq!(c.branch_paths.iter().map(String::as_str).collect::<Vec<_>>(), vec!["p/call", "p/no", "p/yes"]);
    assert!(c.bundle_ids().contains("b/in"));
    assert_eq!(c.deps, vec!["d/catch", "d/else"], "a redeclaration in a branch adds to the variable");
}

#[test]
fn assignment_outside_a_branch_replaces_as_javascript_does() {
    let src = "(function(){var config={config:{mixins:{'t/old':{'m/old':true}}},paths:{'p/a':'x'}};\
config.config={mixins:{'t/new':{'m/new':true,'m/off':true}}};config.config.mixins['t/new']['m/off']=false;config.paths['p/b']='y';\
unknown.config={mixins:{'t/ghost':{'m/ghost':true}}};require.config(config);})();";
    let c = RjsConfig::parse(src).unwrap();
    assert!(!c.mixins.contains_key("t/old"), "replaced");
    assert_eq!(c.mixins["t/new"], vec!["m/new"]);
    assert!(!c.mixins.contains_key("t/ghost"), "not a variable of this function");
    assert!(c.branch_paths.is_empty(), "no branch, nothing uncertain");
    assert_eq!(c.paths["p/b"], "y");
}

#[test]
fn a_false_in_a_branch_call_does_not_switch_a_mixin_off() {
    let src = "(function(){require.config({config:{mixins:{'t/x':{'m/x':true}}}});if(window.a){require.config({config:{mixins:{'t/x':{'m/x':false}}}});}})();";
    assert_eq!(RjsConfig::parse(src).unwrap().mixins["t/x"], vec!["m/x"]);
}
