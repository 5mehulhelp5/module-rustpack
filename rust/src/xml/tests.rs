use super::*;

#[test]
fn parses_attrs_children_text_and_entities() {
    let el = parse(r#"<?xml version="1.0"?><a x="1 &amp; 2"><b>t&lt;u</b><c/><![CDATA[raw]]></a>"#).unwrap();
    assert_eq!(el.name, "a");
    assert_eq!(el.attr("x"), Some("1 & 2"));
    assert_eq!(el.children.len(), 2);
    assert_eq!(el.children[0].text(), "t<u");
    assert_eq!(el.text(), "raw");
}

#[test]
fn rejects_unbalanced() {
    assert!(parse("<a><b></a>").is_err());
}
