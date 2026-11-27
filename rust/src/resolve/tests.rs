use super::*;

fn r() -> Resolver {
    let src = "require.config({map:{'*':{'ko':'knockoutjs/knockout','mage/a':'mage/b','uiComponent':'Magento_Ui/js/lib/core/collection'},\
'Vendor_X/js':{'jquery':'Vendor_X/js/jq'}},paths:{'jquery/ui':'jquery/jquery-ui','cdn':'https://x.test/lib'}});";
    Resolver::new(&RjsConfig::parse(src).unwrap(), true)
}

#[test]
fn relative_ids() {
    let r = r();
    assert_eq!(r.normalize("./b", Some("Magento_Ui/js/form/a")), "Magento_Ui/js/form/b");
    assert_eq!(r.normalize("../c/d", Some("Magento_Ui/js/form/a")), "Magento_Ui/js/c/d");
    assert_eq!(r.normalize("text!./t.html", Some("Mod/js/a")), "text!Mod/js/t.html");
}

#[test]
fn map_per_parent_before_star() {
    let r = r();
    assert_eq!(r.normalize("ko", None), "knockoutjs/knockout");
    assert_eq!(r.normalize("mage/a/sub", None), "mage/b/sub", "prefix match on whole segments");
    assert_eq!(r.normalize("mage/ab", None), "mage/ab");
    assert_eq!(r.normalize("jquery", Some("Vendor_X/js/widget")), "Vendor_X/js/jq");
    assert_eq!(r.normalize("jquery", Some("Other/js/widget")), "jquery");
    assert_eq!(r.normalize("uiComponent", Some("Vendor_X/js/widget")), "Magento_Ui/js/lib/core/collection");
}

#[test]
fn files_with_paths_and_min_resolver() {
    let r = r();
    assert_eq!(r.file_of("jquery/ui").as_deref(), Some("jquery/jquery-ui.min.js"));
    assert_eq!(r.file_of("jquery/ui/widget").as_deref(), Some("jquery/jquery-ui/widget.min.js"));
    assert_eq!(r.file_of("Mod/js/x.min").as_deref(), Some("Mod/js/x.min.js"));
    assert_eq!(r.file_of("cdn/a"), None);
    assert_eq!(r.file_of("Mod/js/x.js"), None);
    assert!(r.is_paths_key("jquery/ui") && !r.is_paths_key("jquery/ui/widget"));
}
