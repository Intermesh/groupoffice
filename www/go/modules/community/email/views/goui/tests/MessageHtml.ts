import {expect} from "chai";
import {spawnSync} from "node:child_process";
import {existsSync, mkdtempSync, rmSync, writeFileSync} from "node:fs";
import {tmpdir} from "node:os";
import {join} from "node:path";
import {pathToFileURL} from "node:url";
import {contentSecurityPolicy, editableHtml, frameDocument, hasExternalContent, htmlToText, sanitizeHtml, textToHtml} from "../script/MessageHtml.js";

const CSP_META = /<meta http-equiv="Content-Security-Policy"[^>]*>/;

describe("MessageHtml", () => {

	describe("editableHtml", () => {
		it("Removes what loads from another server, and styles that would apply to GroupOffice", () => {
			const html = editableHtml('<style>body{display:none}</style><p id="main" class="goui-x" style="color:red">Hi</p>' +
				'<img src="https://tracker.example.com/p.gif"><img src="//tracker.example.com/p.gif"><img src="data:image/png;base64,AA==">' +
				'<table background="https://example.com/bg.png"><tr><td style="background:url(https://example.com/bg.png)">x</td></tr></table>' +
				'<video poster="https://example.com/p.png"></video><svg><image href="https://example.com/a.png"></image></svg>' +
				'<a href="https://example.com/">link</a><script>alert(1)</script>');
			expect(html).to.not.contain("example.com/p.gif");
			expect(html).to.not.contain("bg.png");
			expect(html).to.not.contain("p.png");
			expect(html).to.not.contain("a.png");
			expect(html).to.not.contain("data:");
			expect(html).to.not.contain("<style");
			expect(html).to.not.contain("<script");
			expect(html).to.not.contain("id=");
			expect(html).to.not.contain("class=");
			expect(html).to.contain('style="color:red"');
			expect(html).to.contain('<a href="https://example.com/"');
		});

		it("Removes data attributes, which the composer uses itself", () => {
			// eg. the signature of a message from another GroupOffice, or an image that claims a blob
			const html = editableHtml('<div data-signature="1">Sig</div><img src="cid:a@x" data-blob-id="other" data-cid="b@x">');
			expect(html).to.equal('<div>Sig</div><img src="cid:a@x">');
		});

		it("Keeps what loads from another server in a draft of the user", () => {
			const html = editableHtml('<img src="https://example.com/logo.png" data-x="1"><p style="background:url(https://example.com/bg.png)">x</p>', true);
			expect(html).to.equal('<img src="https://example.com/logo.png"><p style="background:url(https://example.com/bg.png)">x</p>');
		});

		it("Keeps the signature and template of a draft of the user, to replace them", () => {
			expect(editableHtml('<div data-signature="1" data-blob-id="x">Sig</div>', true)).to.equal('<div data-signature="1">Sig</div>');
			expect(editableHtml('<div data-template="1">Text</div>', true)).to.equal('<div data-template="1">Text</div>');
			expect(editableHtml('<div data-template="1">Text</div>')).to.equal('<div>Text</div>');
		});

		it("Keeps the images of the message", () => {
			expect(editableHtml('<img src="cid:logo@x" alt="Logo">')).to.equal('<img src="cid:logo@x" alt="Logo">');
		});
	});

	describe("sanitizeHtml", () => {
		it("Removes scripts and event handlers", () => {
			const {html} = sanitizeHtml('<p>Hi</p><script>alert(1)</script><img src="x" onerror="alert(2)"><svg onload="alert(3)"></svg>');
			expect(html).to.not.contain("<script");
			expect(html).to.not.contain("onerror");
			expect(html).to.not.contain("onload");
			expect(html).to.contain("<p>Hi</p>");
		});

		it("Removes forms, frames and elements that change the document", () => {
			const {html} = sanitizeHtml('<form action="https://example.com"><input name="a"></form><iframe src="https://example.com"></iframe><base href="https://example.com"><meta http-equiv="refresh" content="0;url=https://example.com"><link rel="stylesheet" href="https://example.com/a.css">');
			for (const tag of ["<form", "<input", "<iframe", "<base", "<meta", "<link"]) {
				expect(html).to.not.contain(tag);
			}
		});

		it("Opens links in a new window, also links in SVG", () => {
			const {html} = sanitizeHtml('<a href="https://example.com/" target="_top">html</a>' +
				'<map><area href="https://example.com/" target="_top"></map>' +
				'<svg><a href="https://example.com/" target="_top"><text>svg</text></a></svg>');
			const div = document.createElement("div");
			div.innerHTML = html;
			const links = div.querySelectorAll("a, area");
			expect(links.length).to.equal(3);
			links.forEach(link => {
				expect(link.getAttribute("target")).to.equal("_blank");
				expect(link.getAttribute("rel")).to.equal("noopener noreferrer");
			});
		});

		it("Removes javascript: links", () => {
			const {html} = sanitizeHtml('<a href="javascript:alert(1)">x</a><svg><a href="javascript:alert(2)"><text>y</text></a></svg>');
			expect(html).to.not.contain("javascript:");
		});

		it("Keeps the styles of the head", () => {
			const {html, style} = sanitizeHtml('<html><head><style>.x{color:red}</style></head><body><p class="x">Hi</p></body></html>');
			expect(style).to.contain(".x{color:red}");
			expect(html).to.not.contain("<style");
		});
	});

	describe("textToHtml", () => {
		it("Escapes the text", () => {
			expect(textToHtml('<b>"bold"</b> & more')).to.equal('<div class="text-part">&lt;b&gt;&quot;bold&quot;&lt;/b&gt; &amp; more</div>');
		});
	});

	describe("htmlToText", () => {
		it("Keeps the lines of breaks and blocks, without styles and scripts", () => {
			const text = htmlToText('<style>p{color:red}</style><p>Dear&nbsp;Ann,</p><div>Line 1<br>Line 2</div>' +
				'<script>alert(1)</script><ul><li>One</li><li>Two</li></ul><p></p><p></p><p>Bye &amp; thanks</p>');
			expect(text).to.equal("Dear Ann,\nLine 1\nLine 2\nOne\nTwo\n\nBye & thanks");
		});

		it("Doesn't load images", () => {
			expect(htmlToText('<img src="https://tracker.example.com/p.gif" onerror="alert(1)">Hi')).to.equal("Hi");
		});
	});

	describe("hasExternalContent", () => {
		it("Counts images and styles from other servers, not links", () => {
			expect(hasExternalContent('<a href="https://example.com/">x</a>', "")).to.be.false;
			expect(hasExternalContent('<img src="https://example.com/a.png">', "")).to.be.true;
			expect(hasExternalContent("", "body{background:url(https://example.com/a.png)}")).to.be.true;
			expect(hasExternalContent('<img src="blob:http://localhost/1">', "")).to.be.false;
		});
	});

	describe("frameDocument", () => {
		it("Starts with the Content Security Policy", () => {
			const doc = frameDocument("<p>x</p>", ".x{}", false);
			expect(doc.startsWith('<!DOCTYPE html><html><head><meta http-equiv="Content-Security-Policy" content="' + contentSecurityPolicy(false) + '">')).to.be.true;
		});

		it("Hides the reply links of a calendar invitation, before the styles of the message", () => {
			const doc = frameDocument('<div class="foot go-hidden"><a href="https://example.com/">Accept</a></div>', ".foot{display:block}", false);
			expect(doc.indexOf(".go-hidden{display:none!important}")).to.be.greaterThan(-1);
			expect(doc.indexOf(".go-hidden{display:none!important}")).to.be.lessThan(doc.indexOf(".foot{display:block}"));
		});

		it("Allows no scripts, also with images from other servers allowed", () => {
			for (const allowExternal of [false, true]) {
				const directives = contentSecurityPolicy(allowExternal).split(";").map(d => d.trim());
				expect(directives).to.include("script-src 'none'");
				expect(directives).to.include("default-src 'none'");
				expect(directives).to.include("frame-src 'none'");
				expect(directives).to.include("form-action 'none'");
			}
		});

		/**
		 * The Content Security Policy on its own, without DOMPurify: unsanitized HTML in the frame document must not run.
		 * jsdom doesn't enforce a CSP, so this runs in Chrome. The control frame has the same document without the CSP:
		 * its payloads must run, or the test can't see a script that runs.
		 */
		it("Runs no scripts of unsanitized HTML in Chrome", function () {
			const chrome = findChrome();
			if (!chrome) {
				this.skip();
			}
			this.timeout(60000);

			const payload = (frame: string) =>
				`<script>parent.ran('${frame}', 'script')</script>` +
				`<img src="about:invalid" onerror="parent.ran('${frame}', 'onerror')">` +
				`<svg onload="parent.ran('${frame}', 'svg')"></svg>` +
				`<details open ontoggle="parent.ran('${frame}', 'ontoggle')"><summary>x</summary></details>` +
				`<iframe srcdoc="&lt;script&gt;parent.parent.ran('${frame}', 'iframe')&lt;/script&gt;"></iframe>`;

			const control = frameDocument(payload("control"), "", false).replace(CSP_META, "");
			expect(control).to.not.match(CSP_META);

			const frames: Record<string, string> = {
				"protected": frameDocument(payload("protected"), "", false),
				"protected-external": frameDocument(payload("protected-external"), "", true),
				"control": control
			};

			const dir = mkdtempSync(join(tmpdir(), "email-csp-"));
			try {
				const page = join(dir, "test.html");
				writeFileSync(page, '<!DOCTYPE html><html><body><pre id="log"></pre><script>' +
					'window.ran = (frame, kind) => { document.getElementById("log").textContent += frame + ":" + kind + "\\n"; };' +
					'const frames = ' + JSON.stringify(frames).replace(/</g, "\\u003c") + ';' +
					'for (const name in frames) { const f = document.createElement("iframe"); f.srcdoc = frames[name]; document.body.append(f); }' +
					'</script></body></html>');

				const result = spawnSync(chrome!, ["--headless=new", "--disable-gpu", "--no-first-run", "--user-data-dir=" + join(dir, "profile"),
					"--virtual-time-budget=5000", "--dump-dom", pathToFileURL(page).href], {encoding: "utf8", timeout: 50000});

				const log = /<pre id="log">([\s\S]*?)<\/pre>/.exec(result.stdout ?? "");
				expect(log, "Chrome output: " + result.stdout + result.stderr).to.not.be.null;
				const ran = log![1].trim().split("\n").filter(l => l);

				for (const kind of ["script", "onerror", "svg", "ontoggle", "iframe"]) {
					expect(ran, "the control frame runs " + kind).to.include("control:" + kind);
				}
				expect(ran.filter(l => !l.startsWith("control:"))).to.deep.equal([]);
			} finally {
				rmSync(dir, {recursive: true, force: true});
			}
		});
	});
});

function findChrome(): string | undefined {
	const candidates = [
		process.env.CHROME_BIN,
		"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
		"/usr/bin/google-chrome",
		"/usr/bin/chromium",
		"/usr/bin/chromium-browser"
	];
	return candidates.find(c => c && existsSync(c));
}
