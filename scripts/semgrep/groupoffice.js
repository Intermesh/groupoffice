// Test cases for the JavaScript rules in groupoffice.yml. Run them with: semgrep --test scripts/semgrep

// ruleid: go-xss-template-raw
var tpl1 = '<div class="pad go-html-formatted">{greeting:raw}</div>';

// ok: go-xss-template-raw
var tpl2 = '<div class="pad go-html-formatted">{[DOMPurify.sanitize(values.greeting || "")]}</div>';

// ok: go-xss-template-raw
var tpl3 = '<h3>{name}</h3>';

// ruleid: go-xss-template-code-block
var tpl4 = '<small>{[values.emailAddresses[0].email]}</small>';

// ruleid: go-xss-template-code-block
var tpl5 = '<span>{[values.creator.name]}</span>';

// ok: go-xss-template-code-block
var tpl6 = '<small>{[Ext.util.Format.htmlEncode(values.emailAddresses[0].email)]}</small>';

// ok: go-xss-template-code-block
var tpl7 = '<a onclick="go.lookupPrincipal(\'{[values.responsible.id]}\')">{name}</a> ({[values.rs.length]})';

function renderers(record, p, node, entity, value) {
	// ruleid: go-xss-qtip-not-encoded
	p.attr = 'ext:qtip="' + record.data['mailbox'] + '"';

	// ruleid: go-xss-qtip-not-encoded
	var html = `<div ext:qtip="${value}">x</div>`;

	// ok: go-xss-qtip-not-encoded
	p.attr = 'ext:qtip="' + Ext.util.Format.htmlEncode(Ext.util.Format.htmlEncode(record.data['mailbox'])) + '"';

	// ok: go-xss-qtip-not-encoded
	html = `<div ext:qtip="${Ext.util.Format.htmlEncode(Ext.util.Format.htmlEncode(value))}">x</div>`;

	// ok: go-xss-qtip-not-encoded
	html = '<div ext:qtip="' + t('The units budget has been reached!') + '">';

	// ruleid: go-xss-tree-node-settext
	node.setText(entity.name);

	// ruleid: go-xss-tree-node-settext
	node.setText(record.data.name);

	// ok: go-xss-tree-node-settext
	node.setText(Ext.util.Format.htmlEncode(entity.name));

	// ok: go-xss-tree-node-settext
	node.setText(t("New"));

	return html;
}
