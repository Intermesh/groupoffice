/**
 * Does a job of the user's AI assistant in a text document: read it, or make changes and comments
 *
 * Used by the editor plugin (code.js, through callCommand, where it gets the job from Asc.scope) and by the Document
 * Builder script that GroupOffice makes for documents that nobody has open (agent/BuilderJob.php, where it
 * gets the job from the script). It can only use the Api of the document server and the job: the editor runs it on its
 * own.
 *
 * The operations are data and are checked again here. Nothing of a job is run as code.
 *
 * @param {object} [job] {kind: "read"|"edit", label, authorId, operations, viewMode, allowPlainTracking}
 * @return {string} JSON: {ok, data} for reading, {ok, applied, changed, plainTracking, error} for changes
 */
function goAssistantRunJob(job) {
	job = job || Asc.scope.assistantJob;
	var doc = Api.GetDocument();
	// Whether tracked changes are made without an author, see track()
	var plainTracking = false;
	// Whether the document tracks changes itself, which stays so
	var tracksChanges = doc.IsTrackRevisions ? !!doc.IsTrackRevisions() : false;

	/**
	 * Euro-Office (9.3) gives the author of SetAssistantTrackRevisions an incomplete colour: two of the three variants
	 * of a user colour. Its editor then fails as soon as it shows a change of the assistant, reports an error and
	 * closes the document. ONLYOFFICE registers a complete colour. Without the colour, the editor gives the assistant a
	 * complete colour of its own, like any other author. Only this editor is affected: the colour is registered where
	 * the changes are made.
	 *
	 * Up to 9.3.1 the function that registers it has a minified name, so it's found by its code: one argument and two
	 * colours rgb(8, 145, 178). From 9.3.8 it's AscCommon.setUserColorById, which registers a light and a dark colour
	 * but no normal one. It's left out for the assistant, whose user id starts with "uid-".
	 */
	function guardAuthorColor() {
		if (typeof AscCommon === "undefined" || !AscCommon || AscCommon.goAssistantColorGuard) {
			return;
		}
		AscCommon.goAssistantColorGuard = true;

		var setUserColor = AscCommon.setUserColorById;
		if (typeof setUserColor === "function" && String(setUserColor).indexOf("Normal") === -1) {
			AscCommon.setUserColorById = function (userId) {
				if (typeof userId === "string" && userId.indexOf("uid-") === 0) {
					return;
				}
				return setUserColor.apply(this, arguments);
			};
		}

		for (var key in AscCommon) {
			var fn;
			try {
				fn = AscCommon[key];
			} catch (e) {
				continue;
			}
			if (typeof fn === "function" && fn.length === 1) {
				var code = String(fn);
				if (code.indexOf("(8,145,178,255)") !== -1 && code.split("new ").length === 3) {
					AscCommon[key] = function () {
					};
				}
			}
		}
	}

	/**
	 * Track the changes as the assistant's. The Document Builder of Euro-Office can't
	 * (SetAssistantTrackRevisions fails), so there they're tracked without an author when the job allows it, and
	 * GroupOffice adds the author to the saved file.
	 */
	function track(on) {
		if (!plainTracking) {
			try {
				if (on) {
					guardAuthorColor();
				}
				doc.SetAssistantTrackRevisions(on, job.label);
				return;
			} catch (e) {
				if (!job.allowPlainTracking || !on) {
					throw e;
				}
				plainTracking = true;
			}
		}
		doc.SetTrackRevisions(on || tracksChanges);
	}

	function text(el) {
		return el && el.GetText ? String(el.GetText()).replace(/\r?\n$/, "").replace(/\r\n/g, "\n") : "";
	}

	function read() {
		var elements = [];
		for (var i = 0; i < doc.GetElementsCount(); i++) {
			var el = doc.GetElement(i);
			var type = el.GetClassType();
			var element = {index: i, type: type, text: type === "paragraph" ? text(el) : ""};
			var drawings = type === "paragraph" && el.GetAllDrawingObjects ? el.GetAllDrawingObjects().length : 0;
			if (drawings) {
				element.images = drawings;
			}
			elements.push(element);
		}

		var comments = [];
		var all = doc.GetAllComments ? doc.GetAllComments() : [];
		for (var c = 0; c < all.length; c++) {
			comments.push({
				author: all[c].GetAuthorName(),
				text: all[c].GetText(),
				quote: all[c].GetQuoteText ? all[c].GetQuoteText() : null
			});
		}

		var revisions = [];
		var report = doc.GetReviewReport ? doc.GetReviewReport() : {};
		for (var author in report) {
			if (!Object.prototype.hasOwnProperty.call(report, author) || !Array.isArray(report[author])) {
				continue;
			}
			for (var r = 0; r < report[author].length; r++) {
				var item = report[author][r];
				revisions.push({
					author: author,
					type: typeof item.Type === "string" ? item.Type : null,
					text: typeof item.Value === "string" ? item.Value : null
				});
			}
		}

		return {markdown: doc.ToMarkdown ? doc.ToMarkdown() : null, elements: elements, comments: comments, revisions: revisions};
	}

	function paragraph(index) {
		if (typeof index !== "number" || index < 0 || index >= doc.GetElementsCount()) {
			throw "Paragraph " + index + " doesn't exist. Read the document again.";
		}
		var el = doc.GetElement(index);
		if (el.GetClassType() !== "paragraph") {
			throw "Element " + index + " isn't a paragraph.";
		}
		return el;
	}

	function find(el, index, search) {
		var ranges = el.Search(search, true) || [];
		if (ranges.length !== 1) {
			throw (ranges.length ? "The text is found " + ranges.length + " times" : "The text isn't found") +
				" in paragraph " + index + ". Read the document again.";
		}
		return ranges[0];
	}

	// An image of GroupOffice, see agent/Images.php. Never a URL, which the editor would download.
	var IMAGE_SRC = /^data:image\/(png|jpeg|gif|bmp);base64,[A-Za-z0-9+\/]+={0,2}$/;

	function imageParagraph(op) {
		if (typeof op.src !== "string" || !IMAGE_SRC.test(op.src) || typeof op.widthEmu !== "number" || op.widthEmu < 1 ||
			typeof op.heightEmu !== "number" || op.heightEmu < 1) {
			throw "The image is invalid.";
		}
		var image = Api.CreateImage(op.src, Math.round(op.widthEmu), Math.round(op.heightEmu));
		// Only the Document Builder of ONLYOFFICE has it
		if (typeof op.description === "string" && op.description !== "" && typeof image.SetDescription === "function") {
			image.SetDescription(op.description);
		}
		var p = Api.CreateParagraph();
		p.AddDrawing(image);
		return p;
	}

	function newParagraph(value) {
		var p = Api.CreateParagraph();
		p.AddText(value);
		return p;
	}

	if (job.kind === "read") {
		return JSON.stringify({ok: true, data: read()});
	}

	var applied = 0, changed = false;
	try {
		for (var o = 0; o < job.operations.length; o++) {
			var op = job.operations[o];
			if (op.type === "addComment") {
				var target = paragraph(op.paragraph);
				var range = op.find ? find(target, op.paragraph, op.find) : target;
				if (!Api.AddComment(range, op.text, job.label, job.authorId)) {
					throw "The comment couldn't be added.";
				}
			} else {
				if (job.viewMode) {
					throw "The document is open read-only in the editor.";
				}
				track(true);
				try {
					if (op.type === "replaceText") {
						var found = find(paragraph(op.paragraph), op.paragraph, op.find);
						found.Delete();
						if (op.replace !== "") {
							found.AddText(op.replace, "after");
						}
					} else if (op.type === "insertParagraphs") {
						var lines = op.text.split("\n");
						var position = op.after + 1;
						if (op.after < -1 || op.after >= doc.GetElementsCount()) {
							throw "Element " + op.after + " doesn't exist. Read the document again.";
						}
						for (var l = 0; l < lines.length; l++) {
							doc.AddElement(position + l, newParagraph(lines[l]));
						}
					} else if (op.type === "insertImage") {
						if (op.after < -1 || op.after >= doc.GetElementsCount()) {
							throw "Element " + op.after + " doesn't exist. Read the document again.";
						}
						doc.AddElement(op.after + 1, imageParagraph(op));
					} else {
						throw "Unknown operation.";
					}
				} finally {
					track(false);
				}
				changed = true;
			}
			applied++;
		}
	} catch (e) {
		return JSON.stringify({ok: false, applied: applied, changed: changed, plainTracking: plainTracking, error: String(e)});
	}
	return JSON.stringify({ok: true, applied: applied, changed: changed, plainTracking: plainTracking});
}
