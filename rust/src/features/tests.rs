use super::*;

const CONFIG: &str = "<?php\n// comment with return\nreturn [\n  'modules' => [\n    'Magento_Store' => 1,\n    'Vendor_X' => 0,\n  ],\n  'system' => array(\n    'default' => [\n      'rustpack' => ['build' => ['template_pack' => '0', 'preload' => false, 'idle_prefetch' => 1]],\n    ],\n  ),\n];\n";

#[test]
fn reads_nested_arrays() {
    let v = php_array(CONFIG).unwrap();
    assert_eq!(v.get(&["modules", "Magento_Store"]), Some(&Php::Scalar("1".into())));
    assert_eq!(v.get(&["system", "default", "rustpack", "build", "template_pack"]), Some(&Php::Scalar("0".into())));
    assert!(v.get(&["system", "websites"]).is_none());
}

fn root(name: &str, config: &str) -> std::path::PathBuf {
    let d = std::env::temp_dir().join(format!("rustpack-features-{name}-{}", std::process::id()));
    std::fs::create_dir_all(d.join("app/etc")).unwrap();
    std::fs::write(d.join("app/etc/config.php"), config).unwrap();
    d
}

#[test]
fn defaults_config_and_overrides() {
    let d = root("plain", "<?php return ['modules' => ['A_B' => 1]];");
    assert_eq!(Features::load(&d, &[]).unwrap(), Features::default());
    let d2 = root("set", CONFIG);
    let f = Features::load(&d2, &[]).unwrap();
    assert!(!f.template_pack && f.shapes && !f.preload && f.idle_prefetch);
    let f = Features::load(&d2, &["template_pack=on".into(), "shapes=off".into()]).unwrap();
    assert!(f.template_pack && !f.shapes);
    assert!(matches!(Features::load(&d2, &["nope=on".into()]), Err(Error::Usage(_))));
    assert!(matches!(Features::load(&d2, &["preload=maybe".into()]), Err(Error::Usage(_))));
    assert!(matches!(Features::load(&d2, &["preload".into()]), Err(Error::Usage(_))));
    let _ = std::fs::remove_dir_all(d);
    let _ = std::fs::remove_dir_all(d2);
}

#[test]
fn an_unknown_config_value_is_a_usage_error_naming_the_key() {
    let d = root("bad", "<?php return ['system' => ['default' => ['rustpack' => ['build' => ['shapes' => 'yes']]]]];");
    match Features::load(&d, &[]) {
        Err(Error::Usage(m)) => assert!(m.contains("system/default/rustpack/build/shapes") && m.contains("'yes'"), "{m}"),
        other => panic!("{other:?}"),
    }
    let _ = std::fs::remove_dir_all(d);
}
