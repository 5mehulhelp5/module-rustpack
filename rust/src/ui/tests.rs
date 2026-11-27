use super::*;

fn write(root: &std::path::Path, rel: &str, body: &str) {
    let p = root.join(rel);
    std::fs::create_dir_all(p.parent().unwrap()).unwrap();
    std::fs::write(p, body).unwrap();
}

#[test]
fn component_files_come_in_merge_order_and_only_when_they_are_files() {
    let root = std::env::temp_dir().join(format!("rustpack-ui-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&root);
    write(&root, "app/etc/config.php", "<?php\nreturn [\n    'modules' => [\n        'Vendor_One' => 1,\n        'Vendor_Two' => 1,\n    ],\n];\n");
    for m in ["One", "Two"] {
        write(
            &root,
            &format!("app/code/Vendor/{m}/registration.php"),
            &format!("<?php\nuse Magento\\Framework\\Component\\ComponentRegistrar;\nComponentRegistrar::register(ComponentRegistrar::MODULE, 'Vendor_{m}', __DIR__);\n"),
        );
    }
    write(&root, "app/code/Vendor/One/view/base/ui_component/a_form.xml", "<form/>");
    write(&root, "app/code/Vendor/One/view/adminhtml/ui_component/a_form.xml", "<form/>");
    write(&root, "app/code/Vendor/Two/view/adminhtml/ui_component/a_form.xml", "<form/>");
    write(&root, "app/code/Vendor/Two/view/frontend/ui_component/a_form.xml", "<form/>");
    write(&root, "app/code/Vendor/Two/view/adminhtml/ui_component/b_grid.xml", "<listing/>");
    // a folder with the name of a component file is not a file
    std::fs::create_dir_all(root.join("app/code/Vendor/One/view/adminhtml/ui_component/c_dir.xml")).unwrap();
    let theme = root.join("app/design/adminhtml/Vendor/admin");
    write(&theme, "Vendor_Two/ui_component/a_form.xml", "<form/>");
    let shop = Shop::load(&root).unwrap();
    let chain = vec![("Vendor/admin".to_string(), theme.clone())];
    let dirs = ComponentDirs::new(&shop, "adminhtml", &chain);
    let code = root.join("app/code/Vendor");
    assert_eq!(
        dirs.files("a_form"),
        vec![
            code.join("One/view/base/ui_component/a_form.xml"),
            code.join("One/view/adminhtml/ui_component/a_form.xml"),
            code.join("Two/view/adminhtml/ui_component/a_form.xml"),
            theme.join("Vendor_Two/ui_component/a_form.xml"),
        ],
        "module order (base, then the area), then the theme; another area's file is not taken"
    );
    assert_eq!(dirs.files("b_grid"), vec![code.join("Two/view/adminhtml/ui_component/b_grid.xml")]);
    assert_eq!(dirs.files("c_dir"), Vec::<PathBuf>::new());
    assert_eq!(dirs.files("none"), Vec::<PathBuf>::new());
    // the class file answer is the same when asked again
    write(&root, "app/code/Vendor/One/Block/Thing.php", "<?php\nnamespace Vendor\\One\\Block;\nclass Thing {}\n");
    let first = shop.class_file("\\Vendor\\One\\Block\\Thing");
    assert_eq!(first, Some(code.join("One/Block/Thing.php")));
    assert_eq!(shop.class_file("Vendor\\One\\Block\\Thing"), first);
    assert_eq!(shop.class_file("Vendor\\One\\Block\\Missing"), None);
    assert_eq!(shop.class_file("Vendor\\One\\Block\\Missing"), None);
    let _ = std::fs::remove_dir_all(root);
}
